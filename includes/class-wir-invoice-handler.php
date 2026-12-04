<?php
/**
 * Invoice Handler for Woo Invoice to RepairShopr
 * 
 * Handles invoice creation and management in RepairShopr
 */

if (!defined('ABSPATH')) {
    exit;
}

class WIR_Invoice_Handler {

    /**
     * Default largest difference (dollars) the rounding line may cover.
     */
    const DEFAULT_ROUNDING_MAX = 1.00;

    /**
     * Mismatch notes already added in this request.
     *
     * @var array
     */
    private static $noted = array();

    /**
     * Dollar amount to integer cents.
     *
     * @param mixed $amount
     * @return int
     */
    private static function to_cents($amount) {
        return (int) round(floatval($amount) * 100);
    }

    /**
     * @param int $cents
     * @return string
     */
    private static function money($cents) {
        return number_format($cents / 100, 2, '.', '');
    }

    /**
     * Largest difference, in cents, the rounding line may cover.
     *
     * @return int
     */
    public static function get_rounding_max_cents() {
        $max = trim((string) get_option('woo_inv_to_rs_rounding_correction_max', ''));
        return self::to_cents($max === '' ? self::DEFAULT_ROUNDING_MAX : $max);
    }

    /**
     * @param int $invoice_id
     * @return array|WP_Error RS invoice
     */
    private static function fetch_invoice($invoice_id) {
        $res = WIR_API_Client::get('invoices/' . $invoice_id);
        if (is_wp_error($res)) {
            return $res;
        }
        if (!isset($res['invoice']) || !is_array($res['invoice'])) {
            return new WP_Error('wir_invoice_unreadable', 'unexpected response');
        }
        return $res['invoice'];
    }

    /**
     * Make the RepairShopr invoice total equal the WooCommerce order total, to the cent.
     *
     * 1. Restore product line quantities RS changed (it saves serialized products at qty 0).
     * 2. Cover any difference left, up to the rounding limit, with the rounding correction
     *    line (adjusting it if the invoice already has one).
     *
     * Never changes an invoice that already has payments on it.
     *
     * @param WC_Order $order
     * @param int $invoice_id RepairShopr invoice ID
     * @return array { match: bool, rs_total: string, wc_total: string, changes: string[], error: string, reason: string }
     */
    public static function reconcile_invoice_total($order, $invoice_id) {
        $wc_cents = self::to_cents($order->get_total());
        $result = array(
            'match' => false,
            'rs_total' => '?',
            'wc_total' => self::money($wc_cents),
            'changes' => array(),
            'error' => '',
            'reason' => '',
        );

        $invoice = self::fetch_invoice($invoice_id);
        if (is_wp_error($invoice)) {
            $result['error'] = 'Could not read the RepairShopr invoice (' . $invoice->get_error_message() . ').';
            return $result;
        }
        $rs_cents = self::to_cents(isset($invoice['total']) ? $invoice['total'] : 0);
        $result['rs_total'] = self::money($rs_cents);
        error_log('woo_inv_to_rs: Reconcile invoice ' . $invoice_id . ' - WC Total: ' . $result['wc_total'] . ', RS Total: ' . $result['rs_total']);

        if ($rs_cents === $wc_cents) {
            $result['match'] = true;
            return $result;
        }

        if (!empty($invoice['payments'])) {
            $result['reason'] = 'The invoice already has payments, so the plugin did not change it.';
            return $result;
        }

        $lines = isset($invoice['line_items']) && is_array($invoice['line_items']) ? $invoice['line_items'] : array();

        // 1. Quantities. The plugin sends the product SKU as the RS product_id.
        $expected = array();
        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            $sku = $product ? trim((string) $product->get_sku()) : '';
            if ($sku === '') {
                continue;
            }
            $expected[$sku] = (isset($expected[$sku]) ? $expected[$sku] : 0) + (int) $item->get_quantity();
        }
        $lines_by_product = array();
        foreach ($lines as $line) {
            if (isset($line['product_id']) && $line['product_id'] !== null && $line['product_id'] !== '') {
                $lines_by_product[(string) $line['product_id']][] = $line;
            }
        }

        $quantities_changed = false;
        foreach ($expected as $sku => $qty) {
            // Only fix the unambiguous case: exactly one RS line for this product.
            if (empty($lines_by_product[$sku]) || count($lines_by_product[$sku]) !== 1) {
                continue;
            }
            $line = $lines_by_product[$sku][0];
            $rs_qty = isset($line['quantity']) ? floatval($line['quantity']) : 0.0;
            if (abs($rs_qty - $qty) < 0.001 || !isset($line['id'])) {
                continue;
            }
            $name = isset($line['item']) ? $line['item'] : (isset($line['name']) ? $line['name'] : '');
            $body = array(
                'id' => $line['id'],
                'item' => $name,
                'name' => isset($line['name']) ? $line['name'] : $name,
                'quantity' => $qty,
                'price' => isset($line['price']) ? floatval($line['price']) : 0.0,
                'taxable' => !empty($line['taxable']),
            );
            error_log('woo_inv_to_rs: Fixing quantity on invoice ' . $invoice_id . ' line ' . $line['id'] . ' from ' . $rs_qty . ' to ' . $qty . ': ' . json_encode($body));
            if (WIR_API_Client::update_line_item($invoice_id, $line['id'], $body)) {
                $result['changes'][] = sprintf('set "%s" quantity from %s to %d', $name, rtrim(rtrim(number_format($rs_qty, 2, '.', ''), '0'), '.'), $qty);
                $quantities_changed = true;
            } else {
                error_log('woo_inv_to_rs: Quantity fix failed for invoice ' . $invoice_id . ' line ' . $line['id']);
            }
        }

        if ($quantities_changed) {
            $invoice = self::fetch_invoice($invoice_id);
            if (is_wp_error($invoice)) {
                $result['error'] = 'Could not re-read the RepairShopr invoice (' . $invoice->get_error_message() . ').';
                return $result;
            }
            $rs_cents = self::to_cents(isset($invoice['total']) ? $invoice['total'] : 0);
            $result['rs_total'] = self::money($rs_cents);
            $lines = isset($invoice['line_items']) && is_array($invoice['line_items']) ? $invoice['line_items'] : array();
            if ($rs_cents === $wc_cents) {
                $result['match'] = true;
                return $result;
            }
        }

        // 2. Rounding line for what is left.
        $rounding_product_id = trim((string) get_option('woo_inv_to_rs_rounding_correction_product_id', ''));
        $max_cents = self::get_rounding_max_cents();
        $diff = $wc_cents - $rs_cents;

        if ($rounding_product_id === '') {
            $result['reason'] = 'No Rounding Correction Product ID is set, so the plugin could not add a rounding line.';
            return $result;
        }
        if (abs($diff) > $max_cents) {
            $result['reason'] = sprintf('The $%s difference is over the $%s rounding limit, so the plugin did not cover it with a rounding line.', self::money(abs($diff)), self::money($max_cents));
            return $result;
        }

        $rounding_name = trim((string) get_option('woo_inv_to_rs_rounding_correction_name', ''));
        if ($rounding_name === '') {
            $rounding_name = 'Rounding Correction';
        }

        // RS may tax the rounding line if its product is taxable; a second pass absorbs that.
        for ($pass = 0; $pass < 2 && $diff !== 0; $pass++) {
            $existing = null;
            foreach ($lines as $line) {
                if (isset($line['product_id']) && (string) $line['product_id'] === $rounding_product_id && isset($line['id'])) {
                    $existing = $line;
                    break;
                }
            }

            if ($existing) {
                $line_id = $existing['id'];
                $qty = isset($existing['quantity']) && floatval($existing['quantity']) > 0 ? floatval($existing['quantity']) : 1.0;
                $new_price_cents = self::to_cents(isset($existing['price']) ? $existing['price'] : 0) + (int) round($diff / $qty);
            } else {
                $added = WIR_API_Client::add_line_item($invoice_id, array(
                    'id' => 0,
                    'line_discount_percent' => 0,
                    'discount_dollars' => '0',
                    'product_id' => $rounding_product_id,
                    'price' => $diff / 100,
                    'cost' => 0,
                    'quantity' => 1,
                    'taxable' => false,
                ));
                if (!$added || !isset($added['id'])) {
                    $result['error'] = 'Could not add the rounding line to the RepairShopr invoice.';
                    return $result;
                }
                $line_id = $added['id'];
                $qty = 1.0;
                $new_price_cents = $diff;
            }

            // Set the price with a PUT, as for the fee line: RS uses the product price on add.
            $updated = WIR_API_Client::update_line_item($invoice_id, $line_id, array(
                'id' => $line_id,
                'line_discount_percent' => 0,
                'discount_dollars' => '0',
                'item' => $rounding_name,
                'name' => $rounding_name,
                'price' => $new_price_cents / 100,
                'quantity' => $qty,
                'cost' => 0,
                'taxable' => false,
            ));
            if (!$updated) {
                $result['error'] = 'Could not set the rounding line price on the RepairShopr invoice.';
                return $result;
            }
            $result['changes'][] = sprintf('%s a %s line of $%s', $existing ? 'set' : 'added', $rounding_name, self::money($new_price_cents));
            error_log('woo_inv_to_rs: Rounding line ' . $line_id . ' on invoice ' . $invoice_id . ' set to ' . self::money($new_price_cents));

            $invoice = self::fetch_invoice($invoice_id);
            if (is_wp_error($invoice)) {
                $result['error'] = 'Could not re-read the RepairShopr invoice (' . $invoice->get_error_message() . ').';
                return $result;
            }
            $rs_cents = self::to_cents(isset($invoice['total']) ? $invoice['total'] : 0);
            $result['rs_total'] = self::money($rs_cents);
            $lines = isset($invoice['line_items']) && is_array($invoice['line_items']) ? $invoice['line_items'] : array();
            $diff = $wc_cents - $rs_cents;
        }

        $result['match'] = ($diff === 0);
        if (!$result['match']) {
            $result['reason'] = 'The total still did not match after adding the rounding line. Check that the rounding product is not taxable in RepairShopr.';
        }
        return $result;
    }

    /**
     * Record what reconcile_invoice_total did as an order note, and alert when the
     * invoice still does not match.
     *
     * @param WC_Order $order
     * @param string $invoice_number
     * @param array $reconcile Result of reconcile_invoice_total()
     * @param bool $notify Email an alert on mismatch
     * @return string Problem message, or '' when the totals match
     */
    public static function report_reconcile($order, $invoice_number, $reconcile, $notify) {
        if (!empty($reconcile['changes'])) {
            $order->add_order_note(sprintf(
                'RepairShopr invoice %s adjusted to match the order total ($%s): %s.',
                $invoice_number,
                $reconcile['wc_total'],
                implode('; ', $reconcile['changes'])
            ));
        }

        if ($reconcile['match']) {
            return '';
        }

        if ($reconcile['error'] !== '') {
            $msg = sprintf('Could not confirm that RepairShopr invoice %s matches the order total of $%s. %s', $invoice_number, $reconcile['wc_total'], $reconcile['error']);
        } else {
            $msg = sprintf(
                'RepairShopr invoice %s total is $%s but the WooCommerce order total is $%s. %s',
                $invoice_number,
                $reconcile['rs_total'],
                $reconcile['wc_total'],
                $reconcile['reason']
            );
        }
        $msg = trim($msg) . ' The payment is held until the totals match: fix the invoice in RepairShopr, then click Send Payment.';

        error_log('woo_inv_to_rs: ' . $msg);
        // Invoice and payment sync run back to back; note the same problem once.
        $note_key = $order->get_id() . '|' . $msg;
        if (!isset(self::$noted[$note_key])) {
            self::$noted[$note_key] = true;
            $order->add_order_note($msg);
        }
        if ($notify) {
            WIR_Notifier::alert($order, $msg);
        }
        return $msg;
    }
    
    /**
     * Check if an invoice already exists in RepairShopr by invoice number
     *
     * @param string $invoice_number The invoice number to check
     * @return array|false Returns invoice data if found, false if not found
     */
    public static function check_invoice_exists($invoice_number) {
        $invoice = WIR_API_Client::get_invoice_by_number($invoice_number);
        
        if ($invoice && isset($invoice['id'])) {
            error_log('woo_inv_to_rs: Invoice ' . $invoice_number . ' found with ID: ' . $invoice['id']);
            return $invoice;
        }
        
        error_log('woo_inv_to_rs: Invoice ' . $invoice_number . ' not found in RepairShopr');
        return false;
    }

    /**
     * Create RepairShopr invoice from WooCommerce order
     * 
     * @param WC_Order $order WooCommerce order object
     * @param int $customer_id RepairShopr customer ID
     * @return bool True on success, false on failure
     */
    public static function create_invoice($order, $customer_id) {
        // Get WooCommerce authoritative totals (these are the correct values)
        $wc_subtotal = $order->get_subtotal();
        $wc_total_tax = $order->get_total_tax();
        $wc_total = $order->get_total();
        $wc_fees_total = 0;
        $wc_discount_total = floatval($order->get_discount_total());
        $coupon_product_id = trim(get_option('woo_inv_to_rs_coupon_product_id', ''));
        $send_coupon_lines = ($coupon_product_id !== '' && $wc_discount_total > 0);
        
        error_log('woo_inv_to_rs: WooCommerce Authoritative Totals - Subtotal: ' . $wc_subtotal . ', Discount: ' . $wc_discount_total . ', Tax: ' . $wc_total_tax . ', Total: ' . $wc_total);

        // Build line_items array from order items with precision handling
        $line_items = array();
        $line_item_totals = array(); // Track individual totals for precision adjustment

        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            $sku = $product ? $product->get_sku() : '';
            $product_id = $sku ? $sku : 0;
            $quantity = $item->get_quantity();
            
            // If coupon lines are exported separately, keep products at their pre-discount subtotal.
            // Otherwise preserve the historic behavior of using WooCommerce's discounted line total.
            $line_total = $send_coupon_lines ? $order->get_line_subtotal($item, false, false) : $item->get_total();
            $price = $quantity > 0 ? $line_total / $quantity : 0;
            
            // Store with high precision for later adjustment
            $line_item_totals[] = $line_total;

            // Only set 'taxable' if the setting is enabled AND the order is taxable (sales tax charged)
            $taxable_flag = (get_option('woo_inv_to_rs_taxable', '1') === '1') && ($wc_total_tax > 0);

            $line_items[] = array(
                'item' => $product ? $product->get_name() : $item->get_name(),
                'name' => $product ? $product->get_name() : $item->get_name(),
                'product_id' => $product_id,
                'quantity' => (int)$quantity,
                'cost' => 0,
                'price' => $price, // Keep high precision initially
                'discount_percent' => 0,
                'taxable' => $taxable_flag,
                'wc_line_total' => $line_total // Store WooCommerce line total for reference
            );
        }

        // Add WooCommerce coupons as RepairShopr discount line items if configured.
        if ($send_coupon_lines) {
            foreach ($order->get_coupon_codes() as $coupon_code) {
                $coupon_discount = 0;
                $coupon_discount_tax = 0;

                foreach ($order->get_items('coupon') as $coupon_item) {
                    if (strcasecmp($coupon_item->get_code(), $coupon_code) === 0) {
                        $coupon_discount += floatval($coupon_item->get_discount());
                        $coupon_discount_tax += floatval($coupon_item->get_discount_tax());
                    }
                }

                if ($coupon_discount <= 0) {
                    continue;
                }

                $coupon_line_total = -1 * $coupon_discount;
                $coupon_name = sprintf('Coupon: %s', $coupon_code);

                error_log('woo_inv_to_rs: Adding coupon discount line "' . $coupon_name . '" with value: ' . $coupon_line_total);

                $line_items[] = array(
                    'product_id' => $coupon_product_id,
                    'quantity' => 1,
                    'cost' => 0,
                    'price' => $coupon_line_total,
                    'discount_percent' => 0,
                    // The product lines go to RS at their pre-discount price and are
                    // taxable on a taxed order. When WooCommerce took tax off for this
                    // coupon, the coupon line must be taxable too, so RS taxes the
                    // discounted amount like WooCommerce did.
                    'taxable' => (get_option('woo_inv_to_rs_taxable', '1') === '1') && ($wc_total_tax > 0) && ($coupon_discount_tax > 0),
                    'upc_code' => '',
                    'tax_note' => '',
                    'wc_line_total' => $coupon_line_total,
                    'coupon_code' => $coupon_code,
                    'force_price_update' => true
                );
                $line_item_totals[] = $coupon_line_total;
            }
        } elseif ($wc_discount_total > 0) {
            error_log('woo_inv_to_rs: Order has coupon discounts, but no RepairShopr coupon Product ID is configured. Coupon line items were not exported.');
        }

        // Add Electronic Payment Fee as a line item if present
        $epf_name = trim(get_option('woo_inv_to_rs_epf_name', 'Electronic Payment Fee'));
        $epf_product_id = trim(get_option('woo_inv_to_rs_epf_product_id', '9263351'));
        if ($epf_name !== '' && $epf_product_id !== '') {
            foreach ($order->get_fees() as $fee) {
                error_log('woo_inv_to_rs: Found fee: ' . $fee->get_name() . ' value: ' . $fee->get_total());
                if ($fee->get_name() == $epf_name) {
                    $fee_total = $fee->get_total();
                    $wc_fees_total += $fee_total;
                    error_log('woo_inv_to_rs: Matched Electronic Payment Fee "' . $epf_name . '" with value: ' . $fee_total);
                    
                    // Only set 'taxable' if the setting is enabled AND the order is taxable (sales tax charged)
                    $taxable_flag = (get_option('woo_inv_to_rs_taxable', '1') === '1') && ($wc_total_tax > 0);
                    
                    $line_items[] = array(
                        'item' => $epf_name,
                        'name' => $epf_name,
                        'product_id' => $epf_product_id,
                        'quantity' => 1,
                        'cost' => 0,
                        'price' => $fee_total, // Keep exact fee amount
                        'discount_percent' => 0,
                        'taxable' => $taxable_flag,
                        'upc_code' => '',
                        'tax_note' => '',
                        'wc_line_total' => $fee_total
                    );
                    $line_item_totals[] = $fee_total;
                    break;
                }
            }
        }

        // Calculate current subtotal from line items
        $calculated_subtotal = array_sum($line_item_totals);
        
        // Apply precision correction to ensure exact match with WooCommerce subtotal after discounts and fees
        $target_subtotal = $wc_subtotal + $wc_fees_total - $wc_discount_total;
        $subtotal_difference = $target_subtotal - $calculated_subtotal;
        
        error_log('woo_inv_to_rs: Subtotal Analysis - WC Subtotal: ' . $wc_subtotal . ', WC Fees: ' . $wc_fees_total . ', Target: ' . $target_subtotal . ', Calculated: ' . $calculated_subtotal . ', Difference: ' . $subtotal_difference);

        // Distribute any rounding difference proportionally across line items
        if (abs($subtotal_difference) > 0.001 && !empty($line_items)) {
            error_log('woo_inv_to_rs: Applying precision correction of ' . $subtotal_difference);
            
            // Find the largest line item to absorb the difference (most stable approach)
            $largest_item_index = 0;
            $largest_amount = 0;
            
            for ($i = 0; $i < count($line_items); $i++) {
                if ($line_items[$i]['wc_line_total'] > $largest_amount) {
                    $largest_amount = $line_items[$i]['wc_line_total'];
                    $largest_item_index = $i;
                }
            }
            
            // Apply the correction to the largest line item
            $quantity = $line_items[$largest_item_index]['quantity'];
            if ($quantity > 0) {
                $adjusted_price = $line_items[$largest_item_index]['price'] + ($subtotal_difference / $quantity);
                $line_items[$largest_item_index]['price'] = $adjusted_price;
                error_log('woo_inv_to_rs: Applied precision correction to line item ' . $largest_item_index . ': ' . $subtotal_difference . ', new price: ' . $adjusted_price);
            }
        }

        // Final formatting of prices for RepairShopr API
        foreach ($line_items as &$item) {
            $item['price'] = number_format($item['price'], 2, '.', '');
            unset($item['wc_line_total']); // Remove our tracking field
        }
        unset($item); // Break reference

        // Create invoice with just the first line item
        $first_line_item = array_shift($line_items);
        $invoice_data = array(
            'balance_due' => '0.00',
            'customer_id' => $customer_id,
            'number' => get_option('woo_inv_to_rs_invoice_prefix', '') . $order->get_order_number(),
            'date' => $order->get_date_created()->format('Y-m-d\TH:i:s.000P'),
            'customer_business_then_name' => $order->get_billing_company() ?: $order->get_formatted_billing_full_name(),
            'due_date' => $order->get_date_created()->format('Y-m-d'),
            'subtotal' => number_format($order->get_subtotal(), 2, '.', ''),
            'total' => number_format($order->get_total(), 2, '.', ''),
            'tax' => number_format($order->get_total_tax(), 2, '.', ''),
            // Only set paid flags if the setting is enabled AND the order is paid
            'verified_paid' => (get_option('woo_inv_to_rs_verified_paid', '1') === '1') && $order->is_paid(),
            'tech_marked_paid' => (get_option('woo_inv_to_rs_tech_marked_paid', '1') === '1') && $order->is_paid(),
            'is_paid' => (get_option('woo_inv_to_rs_is_paid', '1') === '1') && $order->is_paid(),
            'note' => get_option('woo_inv_to_rs_invoice_note', 'Order created from WooCommerce'),
            'line_items' => array($first_line_item)
        );

        // Use complex URL building with fallback like original
        $api_base = get_option('woo_inv_to_rs_api_url', '');
        if ($api_base) {
            $api_url = rtrim($api_base, '/') . '/invoices';
        } else {
            $api_url = get_option('woo_inv_to_rs_invoice_url', 'https://your-subdomain.repairshopr.com/api/v1/invoices');
        }

        error_log('RepairShopr API Request (Create Invoice): ' . json_encode($invoice_data));

        $api_key = WIR_Encryption::get_api_key();
        if (empty($api_key)) {
            error_log('Failed to create invoice in RepairShopr - no API key');
            return false;
        }

        $response = wp_remote_post($api_url, array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_key,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json'
            ),
            'body' => json_encode($invoice_data)
        ));

        error_log('RepairShopr API Response (Create Invoice): ' . wp_remote_retrieve_body($response));

        if (is_wp_error($response)) {
            error_log('RepairShopr API Error: ' . $response->get_error_message());
            return false;
        }

        $response_data = json_decode(wp_remote_retrieve_body($response), true);

        if (!isset($response_data['invoice']['id'])) {
            error_log('Failed to create invoice in RepairShopr');
            return false;
        }

        $invoice = $response_data['invoice'];
        
        if (!$invoice || !isset($invoice['id'])) {
            error_log('Failed to create invoice in RepairShopr');
            return false;
        }

        $invoice_id = $invoice['id'];

        // Add remaining line items one by one
        if (!empty($line_items)) {
            foreach ($line_items as $li) {
                // Check if this is an Electronic Payment Fee BEFORE modifying the line item data
                $epf_name = trim(get_option('woo_inv_to_rs_epf_name', 'Electronic Payment Fee'));
                $epf_product_id = trim(get_option('woo_inv_to_rs_epf_product_id', '9263351'));
                $is_epf = (
                    isset($li['product_id']) && $li['product_id'] == $epf_product_id &&
                    isset($li['item']) && $li['item'] == $epf_name
                );
                $force_price_update = !empty($li['force_price_update']);
                $is_coupon = isset($li['coupon_code']);
                
                error_log('woo_inv_to_rs: Processing line item - EPF Name: "' . $epf_name . '", EPF Product ID: "' . $epf_product_id . '", Is EPF: ' . ($is_epf ? 'true' : 'false'));
                if (isset($li['item'])) {
                    error_log('woo_inv_to_rs: Line item name: "' . $li['item'] . '"');
                }
                if (isset($li['product_id'])) {
                    error_log('woo_inv_to_rs: Line item product_id: "' . $li['product_id'] . '"');
                }
                
                // If product_id is set, do not send 'item' or 'name' (RepairShopr will use the product)
                if (!empty($li['product_id'])) {
                    $li_body = array(
                        'id' => 0,
                        'line_discount_percent' => 0,
                        'discount_dollars' => '0',
                        'product_id' => $li['product_id'],
                        'price' => isset($li['price']) ? floatval($li['price']) : 0.0,
                        'cost' => 0,
                        'quantity' => isset($li['quantity']) ? floatval($li['quantity']) : 1.0,
                        'taxable' => isset($li['taxable']) ? $li['taxable'] : false
                    );

                    if ($force_price_update && !empty($li['item'])) {
                        $li_body['item'] = $li['item'];
                        $li_body['name'] = isset($li['name']) ? $li['name'] : $li['item'];
                    }
                } else {
                    $li_body = array(
                        'id' => 0,
                        'line_discount_percent' => 0,
                        'discount_dollars' => '0',
                        'item' => isset($li['item']) ? $li['item'] : '',
                        'name' => isset($li['item']) ? $li['item'] : '',
                        'price' => isset($li['price']) ? floatval($li['price']) : 0.0,
                        'cost' => 0,
                        'quantity' => isset($li['quantity']) ? floatval($li['quantity']) : 1.0,
                        'taxable' => isset($li['taxable']) ? $li['taxable'] : false
                    );
                }
                
                error_log('RepairShopr API Request (Add Line Item): ' . json_encode($li_body));
                $line_item = WIR_API_Client::add_line_item($invoice_id, $li_body);
                
                if (!$line_item) {
                    error_log('Failed to add line item to invoice ' . $invoice_id);
                } else {
                    // Special handling for Electronic Payment Fee: update price with PUT if needed
                    if (($is_epf || $force_price_update) && isset($line_item['id'])) {
                        $line_item_id = $line_item['id'];
                        $epf_price = isset($li['price']) ? floatval($li['price']) : 0.0;
                        
                        // Debug: Log the original line item data to see what price we have
                        error_log('woo_inv_to_rs: EPF Line Item Debug - Original $li array: ' . json_encode($li));
                        error_log('woo_inv_to_rs: EPF Line Item Debug - Extracted price: ' . $epf_price);
                        
                        // If price is 0, try to get the fee amount directly from the order
                        if ($epf_price == 0.0) {
                            error_log('woo_inv_to_rs: EPF price is 0, attempting to get fee amount directly from order');
                            foreach ($order->get_fees() as $fee) {
                                if ($fee->get_name() == $epf_name) {
                                    $epf_price = floatval($fee->get_total());
                                    error_log('woo_inv_to_rs: Found EPF in order fees with amount: ' . $epf_price);
                                    break;
                                }
                            }
                        }
                        
                        if ($is_coupon) {
                            $rs_item_name = '';
                            if (isset($line_item['item']) && $line_item['item'] !== '') {
                                $rs_item_name = $line_item['item'];
                            } elseif (isset($line_item['name']) && $line_item['name'] !== '') {
                                $rs_item_name = $line_item['name'];
                            }

                            $update_line_item = array(
                                'id' => $line_item_id,
                                'line_discount_percent' => 0,
                                'discount_dollars' => '0',
                                'price' => $epf_price,
                                'cost' => 0,
                                'taxable' => isset($li['taxable']) ? $li['taxable'] : false
                            );

                            if ($rs_item_name !== '') {
                                $update_line_item['item'] = $rs_item_name;
                                $update_line_item['name'] = $rs_item_name;
                            }
                        } else {
                            $update_line_item = array(
                                'id' => $line_item_id,
                                'line_discount_percent' => 0,
                                'discount_dollars' => '0',
                                'item' => isset($li['item']) ? $li['item'] : '',
                                'name' => isset($li['name']) ? $li['name'] : (isset($li['item']) ? $li['item'] : ''),
                                'price' => $epf_price,
                                'cost' => 0,
                                'taxable' => isset($li['taxable']) ? $li['taxable'] : false
                            );
                        }
                        
                        error_log('woo_inv_to_rs: Product-backed line item detected - updating price to: ' . $epf_price);
                        error_log('RepairShopr API Request (Update Product Line Item Price): ' . json_encode($update_line_item));
                        
                        $updated_line_item = WIR_API_Client::update_line_item($invoice_id, $line_item_id, $update_line_item);
                        
                        if ($updated_line_item) {
                            error_log('woo_inv_to_rs: Product-backed line item successfully updated with price: ' . $epf_price);
                            error_log('RepairShopr Line Item Updated: ' . json_encode($updated_line_item));
                        } else {
                            error_log('woo_inv_to_rs: Product-backed line item update failed.');
                        }
                    } elseif ($is_epf || $force_price_update) {
                        error_log('woo_inv_to_rs: Product-backed line item detected but could not get line_item ID from response');
                    }
                }
            }
        }

        // Make the RS invoice total match the order exactly. RS recalculates totals
        // itself (serialized products saved at qty 0, its own tax), and a payment for
        // the order total is not applied to an invoice with a different total.
        $invoice_number = get_option('woo_inv_to_rs_invoice_prefix', '') . $order->get_order_number();
        $reconcile = self::reconcile_invoice_total($order, $invoice_id);
        self::report_reconcile($order, $invoice_number, $reconcile, true);

        error_log('RepairShopr Invoice created successfully with all line items. Invoice ID: ' . $invoice_id);
        return true;
    }

    /**
     * Send invoice to RepairShopr for a given order
     * 
     * @param int $order_id The WooCommerce order ID
     * @return array|bool Result array or boolean
     */
    public static function send_invoice_to_repairshopr($order_id) {
        $order = wc_get_order($order_id);
        
        // Check if the order is paid
        if (!$order->is_paid()) {
            error_log("woo_inv_to_rs: Order $order_id is not paid. Skipping RepairShopr integration.");
            return false;
        }

        $customer_email = $order->get_billing_email();

        error_log("woo_inv_to_rs: Starting to process paid order $order_id for customer email: $customer_email");

        // Check if invoice already exists in RepairShopr
        $invoice_prefix = get_option('woo_inv_to_rs_invoice_prefix', '');
        $invoice_number = $invoice_prefix . $order->get_order_number();
        $existing_invoice = self::check_invoice_exists($invoice_number);
        
        if ($existing_invoice) {
            error_log("woo_inv_to_rs: Invoice $invoice_number already exists in RepairShopr with ID: " . $existing_invoice['id']);
            return array('exists' => true, 'invoice_id' => $existing_invoice['id'], 'message' => 'Invoice already exists in RepairShopr');
        }

        // Get or create customer in RepairShopr
        $customer_id = WIR_Customer_Handler::get_or_create_customer($order);
        if (!$customer_id) {
            error_log('woo_inv_to_rs: Failed to create/find customer in RepairShopr');
            return false;
        }

        // Create invoice in RepairShopr
        $invoice_created = self::create_invoice($order, $customer_id);
        if (!$invoice_created) {
            error_log('woo_inv_to_rs: Failed to create invoice in RepairShopr');
            return false;
        }

        error_log("woo_inv_to_rs: Invoice successfully created in RepairShopr for order $order_id");
        return true;
    }
}

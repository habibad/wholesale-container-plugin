<?php
/*
Plugin Name: Wholesale Container Manager
Description: Assigns delivery vehicles based on volumetric weight using CBM × 333 logic.
Version: 2.0
Author: Md Anikur Rahaman
*/

if (!defined('ABSPATH')) exit;

// ===========================
// Display Status Container
// ===========================
add_action('wp_footer', 'wcm_display_container_fill_status');
function wcm_display_container_fill_status() {
    echo '<div id="container-status-box"></div>';
}

add_action('woocommerce_single_product_summary', function() {
    global $product;
    $length = get_post_meta($product->get_id(), '_length_cm', true);
    $width  = get_post_meta($product->get_id(), '_width_cm', true);
    $height = get_post_meta($product->get_id(), '_height_cm', true);

    if ($length && $width && $height) {
        echo '<p><strong>Dimensions:</strong> ' . esc_html($length) . 'cm × ' . esc_html($width) . 'cm × ' . esc_html($height) . 'cm</p>';
    }
}, 25); // Position after short description


add_action('woocommerce_product_options_general_product_data', function() {
    echo '<div class="options_group">';
    
    woocommerce_wp_text_input([
        'id' => '_length_cm',
        'label' => 'Length (cm)',
        'type' => 'number',
        'custom_attributes' => ['step' => '0.01', 'min' => '0'],
        'description' => 'Product length in centimeters',
        'desc_tip' => true,
    ]);

    woocommerce_wp_text_input([
        'id' => '_width_cm',
        'label' => 'Width (cm)',
        'type' => 'number',
        'custom_attributes' => ['step' => '0.01', 'min' => '0'],
        'description' => 'Product width in centimeters',
        'desc_tip' => true,
    ]);

    woocommerce_wp_text_input([
        'id' => '_height_cm',
        'label' => 'Height (cm)',
        'type' => 'number',
        'custom_attributes' => ['step' => '0.01', 'min' => '0'],
        'description' => 'Product height in centimeters',
        'desc_tip' => true,
    ]);

    echo '<p class="form-field"><strong>CBM (Auto):</strong> <span id="calculated_cbm">—</span></p>';

    echo '</div>';

    // Auto calculation script
    ?>
    <script>
    jQuery(function($) {
        function calculateCBM() {
            const l = parseFloat($('#_length_cm').val()) || 0;
            const w = parseFloat($('#_width_cm').val()) || 0;
            const h = parseFloat($('#_height_cm').val()) || 0;
            const cbm = (l * w * h) / 1000000; // cm³ → m³
            $('#calculated_cbm').text(cbm.toFixed(5));
        }

        $('#_length_cm, #_width_cm, #_height_cm').on('input', calculateCBM);
        calculateCBM();
    });
    </script>
    <?php
});

// ===========================
// Save Dimensions & Auto-Calculated CBM
// ===========================
add_action('woocommerce_process_product_meta', function($post_id) {
    $length = floatval($_POST['_length_cm'] ?? 0);
    $width  = floatval($_POST['_width_cm'] ?? 0);
    $height = floatval($_POST['_height_cm'] ?? 0);

    update_post_meta($post_id, '_length_cm', $length);
    update_post_meta($post_id, '_width_cm',  $width);
    update_post_meta($post_id, '_height_cm', $height);

    // Calculate CBM and save to _cbm
    $cbm = ($length * $width * $height) / 1000000;
    update_post_meta($post_id, '_cbm', $cbm);
});

// ===========================
// Quantity Step Logic
// ===========================
add_filter('woocommerce_quantity_input_args', 'wcm_custom_quantity_step', 10, 2);
function wcm_custom_quantity_step($args, $product) {
    $args['step'] = 10;
    $args['min_value'] = 10;
    return $args;
}

// ===========================
// AJAX Handler
// ===========================
add_action('wp_ajax_wcm_get_container_fill', 'wcm_get_container_fill');
add_action('wp_ajax_nopriv_wcm_get_container_fill', 'wcm_get_container_fill');

function wcm_get_container_fill() {
    $factor = 333;
    $total_cbm = 0;
    $total_real_weight = 0;
    $total_volumetric_weight = 0;

    foreach (WC()->cart->get_cart() as $item) {
        $product = $item['data'];
        $qty = $item['quantity'];
        $real_weight = floatval($product->get_weight()); // kg
        $cbm = floatval(get_post_meta($product->get_id(), '_cbm', true)); // m³

        $total_cbm += $cbm * $qty;
        $total_real_weight += $real_weight * $qty;
        $total_volumetric_weight += ($cbm * $factor) * $qty;
    }

    // Vehicle capacity thresholds
    $vehicles = [
        ['type' => '4-ton Truck',      'cbm' => 12.0,  'vw' => 3996],
        ['type' => '7-ton Truck',      'cbm' => 21.0,  'vw' => 6993],
        ['type' => '10-ton Truck',     'cbm' => 30.0,  'vw' => 9990],
        ['type' => '20-ft Container',  'cbm' => 33.2,  'vw' => 11056],
        ['type' => '40-ft Container',  'cbm' => 67.0,  'vw' => 22311],
    ];

    $assigned_vehicle = null;
    foreach ($vehicles as $v) {
        if ($total_volumetric_weight <= $v['vw']) {
            $assigned_vehicle = $v;
            break;
        }
    }
    if (!$assigned_vehicle) {
        $assigned_vehicle = end($vehicles); // assign largest by default
    }

    $filled_percent = round(($total_volumetric_weight / $assigned_vehicle['vw']) * 100, 2);
    $empty_percent = 100 - $filled_percent;

    wp_send_json_success([
        'vehicle_type' => $assigned_vehicle['type'],
        'shipment_load' => round($total_volumetric_weight, 2),
        'filled_percent' => $filled_percent,
        'empty_percent' => round($empty_percent, 2),
        'cbm' => round($total_cbm, 2),
        'real_weight' => round($total_real_weight, 2),
        'vehicle_capacity' => $assigned_vehicle['vw']
    ]);
}
//###############################custom for product overweight and ###################################

// Function to calculate shipment load
function get_shipment_load_data() {
    $factor = 333;
    $total_cbm = 0;
    $total_real_weight = 0;
    $total_volumetric_weight = 0;

    foreach (WC()->cart->get_cart() as $item) {
        $product = $item['data'];
        $qty = $item['quantity'];
        $real_weight = floatval($product->get_weight());
        $cbm = floatval(get_post_meta($product->get_id(), '_cbm', true));

        $total_cbm += $cbm * $qty;
        $total_real_weight += $real_weight * $qty;
        $total_volumetric_weight += ($cbm * $factor) * $qty;
    }

    $vehicles = [
        ['type' => '4-ton Truck',      'cbm' => 12.0,  'vw' => 3996],
        ['type' => '7-ton Truck',      'cbm' => 21.0,  'vw' => 6993],
        ['type' => '10-ton Truck',     'cbm' => 30.0,  'vw' => 9990],
        ['type' => '20-ft Container',  'cbm' => 33.2,  'vw' => 11056],
        ['type' => '40-ft Container',  'cbm' => 67.0,  'vw' => 22311],
    ];

    $assigned_vehicle = null;
    foreach ($vehicles as $v) {
        if ($total_volumetric_weight <= $v['vw']) {
            $assigned_vehicle = $v;
            break;
        }
    }
    if (!$assigned_vehicle) {
        $assigned_vehicle = end($vehicles);
    }

    return [
        'vehicle_type' => $assigned_vehicle['type'],
        'shipment_load' => round($total_volumetric_weight, 2),
        'cbm' => round($total_cbm, 2),
        'real_weight' => round($total_real_weight, 2),
        'vehicle_capacity' => $assigned_vehicle['vw'],
    ];
}

// Display shipment load label before total
add_action('woocommerce_review_order_before_order_total', 'add_shipment_load_to_checkout_order_table');
function add_shipment_load_to_checkout_order_table() {
    $shipment_data = get_shipment_load_data();
    ?>
    <tr class="woocommerce-shipment-load">
        <th><?php esc_html_e('Shipment Load', 'woocommerce'); ?></th>
        <td><?php echo esc_html($shipment_data['shipment_load']) . ' kg'; ?></td>
    </tr>
    <?php
}


add_action('woocommerce_review_order_before_submit', 'add_more_items_button_before_place_order', 15);
function add_more_items_button_before_place_order() {
    $shipment_data = get_shipment_load_data();

    // Calculate fill percent
    $fill_percent = ($shipment_data['shipment_load'] / $shipment_data['vehicle_capacity']) * 100;
	$vahicle_type = ($shipment_data['vehicle_type']);

    // Only show the button if fill % is less than 100
    if ($fill_percent < 100) {
        // Get shop page URL
        $shop_url = wc_get_page_permalink('shop');
        ?>
        <div class="shipment-load-summary" style="margin-bottom:15px;">
            <a href="https://hashmiszm.com/shop-2/" class="button alt" style="background:#ff5f2e; color:white; border:none;">
                <?php esc_html_e('Add More Items', 'woocommerce'); ?>
            </a>
            <p style="margin-top:10px; font-size: 14px;">
                <?php echo "$vahicle_type is only " . round($fill_percent, 1) . '% filled.'; ?>
            </p>
        </div>
        <?php
    }
}





//##############################################
add_action('woocommerce_after_cart_item_quantity_update', 'wcm_check_cart_overweight_on_update', 10, 4);
function wcm_check_cart_overweight_on_update($cart_item_key, $quantity, $old_quantity, $cart) {
    $factor = 333;
    $total_vw = 0;

    foreach (WC()->cart->get_cart() as $item) {
        $cbm = floatval(get_post_meta($item['product_id'], '_cbm', true));
        $total_vw += $cbm * $factor * $item['quantity'];
    }

    $max_allowed_vw = 22311;

    if ($total_vw > $max_allowed_vw) {
        // Reset quantity back to old
        $cart->set_quantity($cart_item_key, $old_quantity);
        wc_add_notice(__('Shipment Overweight! Cannot exceed maximum capacity.'), 'error');
    }
    else{
        $add_more_link = '<a href="https://hashmiszm.com/shop-2/">Add more item</a>';
    $finish_order_link = '<a style="background:black" href="https://hashmiszm.com/checkout/">Finish Order</a>';
    wc_add_notice( sprintf( __('You still have space for additional items. Would you like to add more products to make the most of your delivery, or finish your order? %s%s'), $add_more_link, $finish_order_link ), 'success' );
    }
}


add_filter('woocommerce_add_to_cart_validation', 'wcm_prevent_overfill_add_to_cart', 10, 5);
function wcm_prevent_overfill_add_to_cart($passed, $product_id, $quantity, $variation_id = null, $variations = null) {
    $factor = 333;
    $product = wc_get_product($product_id);
    $cbm = floatval(get_post_meta($product_id, '_cbm', true));
    $new_item_vw = $cbm * $factor * $quantity;

    // Recalculate existing cart volumetric weight
    $cart_vw = 0;
    foreach (WC()->cart->get_cart() as $item) {
        $item_cbm = floatval(get_post_meta($item['product_id'], '_cbm', true));
        $cart_vw += $item_cbm * $factor * $item['quantity'];
    }

    $total_vw = $cart_vw + $new_item_vw;

    // Max allowed capacity (largest vehicle: 40-ft container)
    $max_allowed_vw = 22311;

   if ($total_vw > $max_allowed_vw) {
    wc_add_notice(__('Shipment Overweight! Cannot add more items.'), 'error');
    return false;
} else {
//     $add_more_link = '<a href="https://hashmiszm.com/shop-2/">Add more item</a>';
// 	   $finish_order_link = '<a href="https://hashmiszm.com/checkout/">Finish Order</a>';
//     wc_add_notice( sprintf( __('Your container has more space. You can add more products. %s%s'), $add_more_link, $finish_order_link ), 'success' );
    return true;
}
}

//###############################custom for product overweight and ###################################

function my_dynamic_image_shortcode($atts) {
    // Shortcode attributes with default
    $atts = shortcode_atts([
        'src' => '', // Image URL
        'alt' => 'Dynamic Image',
        'width' => '100%',
        'height' => 'auto'
    ], $atts, 'dynamic_image');

    // If no image source provided
    if (empty($atts['src'])) {
        return '<div class="container-image"></div>';
    }

    // Output HTML
    $html = '<div class="container-image">';
    $html .= '<img src="' . esc_url($atts['src']) . '" alt="' . esc_attr($atts['alt']) . '" style="width:' . esc_attr($atts['width']) . '; height:' . esc_attr($atts['height']) . ';">';
    $html .= '</div>';

    return $html;
}
add_shortcode('dynamic_image', 'my_dynamic_image_shortcode');

// ===========================
// Frontend Display Script
// ===========================
add_action('wp_footer', 'wcm_global_container_script', 100);
function wcm_global_container_script() {
    ?>
    <script type="text/javascript">
    jQuery(function($) {

        // Helper: convert vehicle name to sanitized image filename
        function sanitizeFilename(name) {
            return name.toLowerCase()
                .replace(/\s+/g, '-')          // Replace spaces with dashes
                .replace(/[^a-z0-9\-]/g, '');  // Remove special characters
        }

        function updateContainerStatus() {
            $.ajax({
                url: '<?php echo admin_url("admin-ajax.php"); ?>',
                method: 'POST',
                data: { action: 'wcm_get_container_fill' },
                success: function(response) {
                    if (response.success) {
                        const data = response.data;

                        // Update text info
                        const target = $('#ashraf_container_value .elementor-widget-container p');
                        const html = `
                            <strong>Vehicle Size:</strong> ${data.vehicle_type}<br>
                            <strong>Shipment Load:</strong> ${data.shipment_load} kg<br>
                            <strong>Filled:</strong> ${data.filled_percent}% |
                            <strong>Empty:</strong> ${data.empty_percent}%
                        `;
                        if (target.length) {
                            target.html(html);
                        }

                        // ✅ Update vehicle image
						const $imageContainer = $('.container-image');
						const sanitized = sanitizeFilename(data.vehicle_type); // e.g. '4-ton-truck'
						const imageUrl = 'https://hashmiszm.com/wp-content/uploads/2025/05/' + sanitized + '.png';

						if ($imageContainer.length) {
							$imageContainer.html(`<img src="${imageUrl}" alt="${data.vehicle_type}" />`);
						}


                        // 🔄 Update progress bar
                        const $bar = $('#containerProgress .bar');
                        const $val = $('#containerProgress span');
                        if ($bar.length && $val.length) {
                            const percent = Math.round(data.filled_percent);
                            $({ p: 0 }).animate({ p: percent }, {
                                duration: 1000,
                                easing: "swing",
                                step: function(p) {
                                    $bar.css({
                                        transform: "rotate(" + (45 + (p * 1.8)) + "deg)"
                                    });
//                                     $val.text("Filled: " + Math.round(p));
										//$val.text(Math.round(p));
										$val.text("");
                                }
                            });
                        }
                    }
                }
            });
        }

        // ✅ Redirect on container status click
        $('#container_status').on('click', function() {
            window.location.href = 'https://hashmiszm.com/cart/';
        });

        // ✅ Trigger updates
        updateContainerStatus();
        $(document.body).on('added_to_cart updated_cart_totals', updateContainerStatus);
        $(document).on('click', '[name="update_cart"]', function() {
            setTimeout(updateContainerStatus, 100);
        });

        // ✅ Update on remove item
        $(document).on('click', '.woocommerce-cart .product-remove a.remove', function(e) {
            const $link = $(this);
            const href = $link.attr('href');

            if (href && href.includes('remove_item')) {
                e.preventDefault();
                $.get(href, function() {
                    $(document.body).trigger('wc_fragment_refresh');
                    updateContainerStatus();
                });
            }
        });
    });
		
		
		document.addEventListener("DOMContentLoaded", function () {
  const containers = document.querySelectorAll("#containerProgress");

  containers.forEach(container => {
    const span = container.querySelector("span");

    if (span) {
      // Remove % if it's part of the text content
      span.textContent = span.textContent.replace('%', '').trim();

      // Also check if there is a text node sibling with %
      const next = span.nextSibling;
      if (next && next.nodeType === Node.TEXT_NODE && next.textContent.includes('%')) {
        next.remove();
      }
    }
  });
});

		
    </script>
    <?php
}


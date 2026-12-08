<?php
/**
 * Plugin Name: Wholesale Price Groups for WooCommerce
 * Description: Create wholesale price groups with custom names and give each one its own discount. Override the price of a single product with a fixed price or an extra discount.
 * Version: 1.0.0
 * Author: A-Creative Studio
 * Author URI: https://a-creativestudio.com/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wholesale-price-groups-for-woocommerce
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

// The Pro version replaces this free version: if Pro is already loaded, this file does nothing.
if ( defined( 'ACWPG_PRO_VERSION' ) ) {
	add_action(
		'admin_notices',
		function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-warning"><p>' . esc_html__( 'Wholesale Price Groups Pro is active, so the free version is not running. You can deactivate the free version.', 'wholesale-price-groups-for-woocommerce' ) . '</p></div>';
			}
		}
	);
	return;
}

// Everything below is inside this condition on purpose. PHP declares the functions found at the top level of a file
// even when the file stops early, which would cause a fatal "Cannot redeclare" error if Pro is loaded together with this version.
if ( ! defined( 'ACWPG_PRO_VERSION' ) ) {

define( 'ACWPG_LITE_VERSION', '1.0.0' );
define( 'ACWPG_FILE', __FILE__ );

// Link to the page where the Pro version is sold. While it is empty, the "Get Pro" button is not shown.
define( 'ACWPG_UPGRADE_URL', 'https://a-creativestudio.com/prezzi-grossisti/' );

/* -------------------------------------------------------------------------
 * 0. Bootstrap: HPOS compatibility, notices
 * ---------------------------------------------------------------------- */

// This plugin does not read or write orders directly, so it is compatible with HPOS.
add_action( 'before_woocommerce_init', 'acwpg_declare_compatibility' );
function acwpg_declare_compatibility() {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', ACWPG_FILE, true );
	}
}

add_action( 'admin_notices', 'acwpg_wc_missing_notice' );
function acwpg_wc_missing_notice() {
	if ( class_exists( 'WooCommerce' ) || ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p>' . esc_html__( 'Wholesale Price Groups requires WooCommerce to be installed and active.', 'wholesale-price-groups-for-woocommerce' ) . '</p></div>';
}

add_filter( 'plugin_action_links_' . plugin_basename( ACWPG_FILE ), 'acwpg_action_links' );
function acwpg_action_links( $links ) {
	$custom = array(
		'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=acwpg_groups' ) ) . '">' . esc_html__( 'Settings', 'wholesale-price-groups-for-woocommerce' ) . '</a>',
	);
	if ( current_user_can( acwpg_cap() ) ) {
		$custom[] = '<a href="' . esc_url( admin_url( 'admin.php?page=acwpg-guide' ) ) . '">' . esc_html__( 'Guide', 'wholesale-price-groups-for-woocommerce' ) . '</a>';

		// Link to the Pro version: the sales page when its address is set, otherwise the comparison page inside the plugin.
		if ( '' !== ACWPG_UPGRADE_URL ) {
			$custom[] = '<a href="' . esc_url( ACWPG_UPGRADE_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Upgrade to Pro', 'wholesale-price-groups-for-woocommerce' ) . '</a>';
		} else {
			$custom[] = '<a href="' . esc_url( admin_url( 'admin.php?page=acwpg-upgrade' ) ) . '">' . esc_html__( 'Upgrade to Pro', 'wholesale-price-groups-for-woocommerce' ) . '</a>';
		}
	}
	return array_merge( $custom, $links );
}

/**
 * Capability needed to see or change anything related to price groups.
 * Customers never have it. It can be restricted further with the 'acwpg_admin_capability' filter
 * (for example to 'manage_options' to allow administrators only).
 */
function acwpg_cap() {
	return apply_filters( 'acwpg_admin_capability', 'manage_woocommerce' );
}

/* -------------------------------------------------------------------------
 * 1. Data helpers: groups, meta keys, sanitising
 * ---------------------------------------------------------------------- */

/**
 * All groups, as [ group_key => [ 'name' => string, 'discount' => float ] ].
 */
function acwpg_get_groups() {
	$groups = get_option( 'acwpg_groups', array() );
	if ( ! is_array( $groups ) ) {
		return array();
	}

	foreach ( $groups as $key => $group ) {
		$groups[ $key ] = wp_parse_args(
			(array) $group,
			array(
				'name'     => '',
				'discount' => 0.0,
			)
		);
	}

	return $groups;
}

function acwpg_get_group( $key ) {
	$groups = acwpg_get_groups();
	return isset( $groups[ $key ] ) ? $groups[ $key ] : null;
}

/**
 * Post meta key for a given rule type and group. Types: price, extra_discount.
 */
function acwpg_meta_key( $type, $group_key ) {
	return '_acwpg_' . $type . '_' . $group_key;
}

/**
 * Group assigned to a user (stored in user meta, never exposed to the front end).
 * Returns '' when the user has no group or the group no longer exists.
 */
function acwpg_get_user_group_key( $user_id = 0 ) {
	$user_id = $user_id ? (int) $user_id : get_current_user_id();
	if ( ! $user_id ) {
		return '';
	}
	$key = get_user_meta( $user_id, '_acwpg_group', true );
	if ( ! is_string( $key ) || '' === $key || null === acwpg_get_group( $key ) ) {
		return '';
	}
	return $key;
}

function acwpg_sanitize_value( $value, $kind ) {
	$value = is_scalar( $value ) ? trim( (string) wc_clean( (string) $value ) ) : '';
	if ( '' === $value ) {
		return '';
	}

	switch ( $kind ) {
		case 'price':
			$number = (float) wc_format_decimal( $value );
			return $number < 0 ? '' : wc_format_decimal( $value );

		case 'percent':
			$number = (float) wc_format_decimal( $value );
			return (string) min( 100, max( 0, $number ) );
	}

	return '';
}

function acwpg_generate_group_key( $name, $taken ) {
	$slug = sanitize_title( $name );
	$slug = preg_replace( '/%[0-9a-f]{2}/i', '', $slug ); // Drop percent-encoded non-latin characters.
	$base = trim( str_replace( '-', '_', $slug ), '_' );
	$base = preg_replace( '/[^a-z0-9_]/', '', strtolower( $base ) );
	$base = substr( $base, 0, 30 );
	if ( '' === $base ) {
		$base = 'group';
	}

	$key = $base;
	$n   = 2;
	while ( isset( $taken[ $key ] ) ) {
		$key = $base . '_' . $n;
		++$n;
	}
	return $key;
}

/* -------------------------------------------------------------------------
 * 2. Settings page: WooCommerce > Settings > Wholesale (create / rename / delete groups)
 * ---------------------------------------------------------------------- */

add_filter( 'woocommerce_settings_tabs_array', 'acwpg_add_settings_tab', 50 );
function acwpg_add_settings_tab( $tabs ) {
	$tabs['acwpg_groups'] = __( 'Wholesale', 'wholesale-price-groups-for-woocommerce' );
	return $tabs;
}

function acwpg_group_row_html( $index, $key, $name, $discount ) {
	$base = 'acwpg_groups[' . $index . ']';
	ob_start();
	?>
	<tr class="acwpg-group-row">
		<td>
			<input type="hidden" name="<?php echo esc_attr( $base . '[key]' ); ?>" value="<?php echo esc_attr( $key ); ?>" />
			<input type="text" class="regular-text" maxlength="60" name="<?php echo esc_attr( $base . '[name]' ); ?>" value="<?php echo esc_attr( $name ); ?>" placeholder="<?php echo esc_attr__( 'e.g. Gold wholesaler', 'wholesale-price-groups-for-woocommerce' ); ?>" />
		</td>
		<td>
			<input type="number" min="0" max="100" step="0.01" style="width:100px" name="<?php echo esc_attr( $base . '[discount]' ); ?>" value="<?php echo esc_attr( $discount ); ?>" />
		</td>
		<td>
			<input type="checkbox" name="<?php echo esc_attr( $base . '[remove]' ); ?>" value="1" />
		</td>
	</tr>
	<?php
	return ob_get_clean();
}

add_action( 'woocommerce_settings_tabs_acwpg_groups', 'acwpg_settings_tab_content' );
function acwpg_settings_tab_content() {
	if ( ! current_user_can( acwpg_cap() ) ) {
		return;
	}

	$groups = acwpg_get_groups();
	$index  = 0;
	?>
	<h2><?php echo esc_html__( 'Wholesale price groups', 'wholesale-price-groups-for-woocommerce' ); ?></h2>
	<p><?php echo esc_html__( 'Create as many groups as you need and give each one any name you like. Assign customers to a group from Users → Edit user. Group names and assignments are only visible to shop administrators: customers never see them.', 'wholesale-price-groups-for-woocommerce' ); ?></p>

	<table class="widefat striped" id="acwpg-groups-table" style="max-width:720px">
		<thead>
			<tr>
				<th><?php echo esc_html__( 'Group name', 'wholesale-price-groups-for-woocommerce' ); ?></th>
				<th><?php echo esc_html__( 'Global discount (%)', 'wholesale-price-groups-for-woocommerce' ); ?></th>
				<th><?php echo esc_html__( 'Remove', 'wholesale-price-groups-for-woocommerce' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php
			foreach ( $groups as $key => $group ) {
				echo acwpg_group_row_html( $index, $key, $group['name'], $group['discount'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside the function.
				++$index;
			}
			?>
		</tbody>
	</table>

	<p><button type="button" class="button" id="acwpg-add-group">+ <?php echo esc_html__( 'Add group', 'wholesale-price-groups-for-woocommerce' ); ?></button></p>

	<p class="description" style="max-width:720px">
		<?php echo esc_html__( 'The global discount applies to the standard price of every product. A fixed price set on a product replaces it; an extra discount set on a product is applied on top of it.', 'wholesale-price-groups-for-woocommerce' ); ?>
		<?php echo esc_html__( 'Removing a group does not delete any customer: they simply go back to standard prices.', 'wholesale-price-groups-for-woocommerce' ); ?>
	</p>

	<p class="description" style="max-width:720px">
		<?php
		printf(
			/* translators: 1: opening link tag, 2: closing link tag. */
			esc_html__( 'Looking for quantity discounts, personal prices, offer dates or CSV import? %1$sSee what Pro adds%2$s.', 'wholesale-price-groups-for-woocommerce' ),
			'<a href="' . esc_url( admin_url( 'admin.php?page=acwpg-upgrade' ) ) . '">',
			'</a>'
		);
		?>
	</p>
	<?php
	$script = 'document.addEventListener( "DOMContentLoaded", function () {'
		. 'var index = ' . (int) $index . ';'
		. 'var body = document.querySelector( "#acwpg-groups-table tbody" );'
		. 'var tpl = ' . wp_json_encode( acwpg_group_row_html( '__INDEX__', '', '', '' ) ) . ';'
		. 'function addRow() { body.insertAdjacentHTML( "beforeend", tpl.replace( /__INDEX__/g, index++ ) ); }'
		. 'document.getElementById( "acwpg-add-group" ).addEventListener( "click", addRow );'
		. 'if ( ! body.children.length ) { addRow(); }'
		. '} );';

	wp_register_script( 'acwpg-groups', false, array(), ACWPG_LITE_VERSION, true );
	wp_enqueue_script( 'acwpg-groups' );
	wp_add_inline_script( 'acwpg-groups', $script );
}

// WooCommerce has already verified the settings nonce before this action fires.
add_action( 'woocommerce_update_options_acwpg_groups', 'acwpg_update_settings' );
function acwpg_update_settings() {
	if ( ! current_user_can( acwpg_cap() ) ) {
		return;
	}

	$old    = acwpg_get_groups();
	$new    = array();
	$posted = ( isset( $_POST['acwpg_groups'] ) && is_array( $_POST['acwpg_groups'] ) ) ? wp_unslash( $_POST['acwpg_groups'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified by WooCommerce; each value is sanitised below.

	foreach ( $posted as $row ) {
		if ( ! is_array( $row ) || ! empty( $row['remove'] ) ) {
			continue;
		}

		$key  = isset( $row['key'] ) ? sanitize_key( $row['key'] ) : '';
		$name = isset( $row['name'] ) ? sanitize_text_field( $row['name'] ) : '';

		if ( '' !== $key && isset( $old[ $key ] ) ) {
			// Existing group: keep it, and keep the old name if the field was left empty by mistake.
			if ( '' === $name ) {
				$name = $old[ $key ]['name'];
			}
		} else {
			// New group: needs a name, and gets a fresh key that never reuses an old one.
			if ( '' === $name ) {
				continue;
			}
			$key = acwpg_generate_group_key( $name, $old + $new );
		}

		$discount = isset( $row['discount'] ) ? (float) wc_format_decimal( wc_clean( $row['discount'] ) ) : 0.0;

		// Other settings already stored for the group (for example by the Pro version) are kept.
		$new[ $key ] = array_merge(
			isset( $old[ $key ] ) ? $old[ $key ] : array(),
			array(
				'name'     => $name,
				'discount' => (float) min( 100, max( 0, $discount ) ),
			)
		);
	}

	update_option( 'acwpg_groups', $new );
}

/* -------------------------------------------------------------------------
 * 3. Product editor: "Wholesale prices" tab (simple, variable and external products)
 * ---------------------------------------------------------------------- */

add_filter( 'woocommerce_product_data_tabs', 'acwpg_add_product_tab' );
function acwpg_add_product_tab( $tabs ) {
	if ( ! current_user_can( acwpg_cap() ) ) {
		return $tabs;
	}

	$tabs['acwpg_wholesale'] = array(
		'label'    => __( 'Wholesale prices', 'wholesale-price-groups-for-woocommerce' ),
		'target'   => 'acwpg_wholesale_data',
		'class'    => array( 'show_if_simple', 'show_if_variable', 'show_if_external' ),
		'priority' => 25,
	);
	return $tabs;
}

add_action( 'woocommerce_product_data_panels', 'acwpg_render_product_panel' );
function acwpg_render_product_panel() {
	if ( ! current_user_can( acwpg_cap() ) ) {
		return;
	}

	$groups = acwpg_get_groups();

	echo '<div id="acwpg_wholesale_data" class="panel woocommerce_options_panel hidden">';

	if ( empty( $groups ) ) {
		echo '<div class="options_group"><p style="margin:12px;">';
		printf(
			/* translators: 1: opening link tag, 2: closing link tag. */
			esc_html__( 'No wholesale groups yet. %1$sCreate your first group%2$s.', 'wholesale-price-groups-for-woocommerce' ),
			'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=acwpg_groups' ) ) . '">',
			'</a>'
		);
		echo '</p></div></div>';
		return;
	}

	echo '<div class="options_group show_if_variable"><p style="margin:12px;">'
		. esc_html__( 'For variable products, set the fixed price and extra discount on each variation (Variations tab).', 'wholesale-price-groups-for-woocommerce' )
		. '</p></div>';

	echo '<div class="options_group show_if_simple show_if_external"><p style="margin:12px;">'
		. esc_html__( 'Optional overrides for each group. A fixed price wins over everything; an extra discount is applied on top of the global discount of the group. Leave the fields empty to use only the global discount.', 'wholesale-price-groups-for-woocommerce' )
		. '</p></div>';

	$currency = get_woocommerce_currency_symbol();

	foreach ( $groups as $key => $group ) {
		echo '<div class="options_group show_if_simple show_if_external">';
		echo '<p style="margin:12px 12px 0;"><strong>' . esc_html( $group['name'] ) . '</strong></p>';

		woocommerce_wp_text_input(
			array(
				'id'          => acwpg_meta_key( 'price', $key ),
				/* translators: %s: currency symbol. */
				'label'       => sprintf( __( 'Fixed price (%s)', 'wholesale-price-groups-for-woocommerce' ), $currency ),
				'desc_tip'    => true,
				'description' => __( 'If set, customers in this group pay exactly this price. Ignores discounts.', 'wholesale-price-groups-for-woocommerce' ),
				'data_type'   => 'price',
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => acwpg_meta_key( 'extra_discount', $key ),
				'label'             => __( 'Extra discount (%)', 'wholesale-price-groups-for-woocommerce' ),
				'desc_tip'          => true,
				'description'       => __( 'Applied on top of the global discount of the group. Ignored if a fixed price is set.', 'wholesale-price-groups-for-woocommerce' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => '100',
					'step' => '0.01',
				),
			)
		);

		echo '</div>';
	}

	echo '</div>';
}

// WooCommerce has already verified the product nonce and the user's permission to edit the product.
add_action( 'woocommerce_process_product_meta', 'acwpg_save_product_meta' );
function acwpg_save_product_meta( $post_id ) {
	if ( ! current_user_can( acwpg_cap() ) ) {
		return;
	}

	$fields = array(
		'price'          => 'price',
		'extra_discount' => 'percent',
	);

	foreach ( acwpg_get_groups() as $key => $group ) {
		foreach ( $fields as $type => $kind ) {
			$meta_key = acwpg_meta_key( $type, $key );
			if ( isset( $_POST[ $meta_key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				update_post_meta( $post_id, $meta_key, acwpg_sanitize_value( wp_unslash( $_POST[ $meta_key ] ), $kind ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
		}
	}
}

/* -------------------------------------------------------------------------
 * 4. Variations: fixed price and extra discount per group
 * ---------------------------------------------------------------------- */

add_action( 'woocommerce_variation_options_pricing', 'acwpg_render_variation_fields', 10, 3 );
function acwpg_render_variation_fields( $loop, $variation_data, $variation ) {
	if ( ! current_user_can( acwpg_cap() ) ) {
		return;
	}

	$currency = get_woocommerce_currency_symbol();

	foreach ( acwpg_get_groups() as $key => $group ) {
		echo '<p class="form-row form-row-full" style="margin-bottom:0;"><strong>' . esc_html( $group['name'] ) . '</strong></p>';

		$price_key = acwpg_meta_key( 'price', $key );
		woocommerce_wp_text_input(
			array(
				'id'            => $price_key . '_' . $loop,
				'name'          => $price_key . '[' . $loop . ']',
				'value'         => get_post_meta( $variation->ID, $price_key, true ),
				/* translators: %s: currency symbol. */
				'label'         => sprintf( __( 'Fixed price (%s)', 'wholesale-price-groups-for-woocommerce' ), $currency ),
				'data_type'     => 'price',
				'wrapper_class' => 'form-row form-row-first',
			)
		);

		$extra_key = acwpg_meta_key( 'extra_discount', $key );
		woocommerce_wp_text_input(
			array(
				'id'                => $extra_key . '_' . $loop,
				'name'              => $extra_key . '[' . $loop . ']',
				'value'             => get_post_meta( $variation->ID, $extra_key, true ),
				'label'             => __( 'Extra discount (%)', 'wholesale-price-groups-for-woocommerce' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => '100',
					'step' => '0.01',
				),
				'wrapper_class'     => 'form-row form-row-last',
			)
		);
	}
}

// WooCommerce has already verified the nonce of the variations save request.
add_action( 'woocommerce_save_product_variation', 'acwpg_save_variation_meta', 10, 2 );
function acwpg_save_variation_meta( $variation_id, $loop ) {
	if ( ! current_user_can( acwpg_cap() ) ) {
		return;
	}

	$fields = array(
		'price'          => 'price',
		'extra_discount' => 'percent',
	);

	foreach ( acwpg_get_groups() as $key => $group ) {
		foreach ( $fields as $type => $kind ) {
			$meta_key = acwpg_meta_key( $type, $key );
			if ( isset( $_POST[ $meta_key ][ $loop ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				update_post_meta( $variation_id, $meta_key, acwpg_sanitize_value( wp_unslash( $_POST[ $meta_key ][ $loop ] ), $kind ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
		}
	}
}

/* -------------------------------------------------------------------------
 * 5. Assigning customers to a group (administrators only, never shown to customers)
 * ---------------------------------------------------------------------- */

add_action( 'show_user_profile', 'acwpg_render_user_field' );
add_action( 'edit_user_profile', 'acwpg_render_user_field' );
function acwpg_render_user_field( $user ) {
	// show_user_profile also fires when a customer opens their own profile: they must never see this.
	if ( ! current_user_can( acwpg_cap() ) ) {
		return;
	}

	$current = get_user_meta( $user->ID, '_acwpg_group', true );
	?>
	<h2><?php echo esc_html__( 'Wholesale pricing', 'wholesale-price-groups-for-woocommerce' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th><label for="acwpg_group"><?php echo esc_html__( 'Price group', 'wholesale-price-groups-for-woocommerce' ); ?></label></th>
			<td>
				<select name="acwpg_group" id="acwpg_group">
					<option value=""><?php echo esc_html__( '— Standard prices —', 'wholesale-price-groups-for-woocommerce' ); ?></option>
					<?php foreach ( acwpg_get_groups() as $key => $group ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $current, $key ); ?>><?php echo esc_html( $group['name'] ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="description"><?php echo esc_html__( 'Only shop administrators can see and change this. Customers never see their group.', 'wholesale-price-groups-for-woocommerce' ); ?></p>
			</td>
		</tr>
	</table>
	<?php
}

// WordPress has already verified the "update-user" nonce before these actions fire.
add_action( 'personal_options_update', 'acwpg_save_user_field' );
add_action( 'edit_user_profile_update', 'acwpg_save_user_field' );
function acwpg_save_user_field( $user_id ) {
	if ( ! current_user_can( acwpg_cap() ) || ! current_user_can( 'edit_user', $user_id ) ) {
		return; // A customer posting this field is silently ignored.
	}

	if ( ! isset( $_POST['acwpg_group'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return;
	}

	$key = sanitize_key( wp_unslash( $_POST['acwpg_group'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

	if ( '' !== $key && null !== acwpg_get_group( $key ) ) {
		update_user_meta( $user_id, '_acwpg_group', $key );
	} else {
		delete_user_meta( $user_id, '_acwpg_group' );
	}
}

add_filter( 'manage_users_columns', 'acwpg_users_column' );
function acwpg_users_column( $columns ) {
	if ( current_user_can( acwpg_cap() ) ) {
		$columns['acwpg_group'] = __( 'Price group', 'wholesale-price-groups-for-woocommerce' );
	}
	return $columns;
}

add_filter( 'manage_users_custom_column', 'acwpg_users_column_content', 10, 3 );
function acwpg_users_column_content( $output, $column_name, $user_id ) {
	if ( 'acwpg_group' !== $column_name || ! current_user_can( acwpg_cap() ) ) {
		return $output;
	}

	$key   = acwpg_get_user_group_key( $user_id );
	$group = ( '' !== $key ) ? acwpg_get_group( $key ) : null;

	return $group ? esc_html( $group['name'] ) : '—';
}

/* -------------------------------------------------------------------------
 * 6. Price calculation
 * Priority: fixed price > global group discount (+ extra discount) > standard price.
 * ---------------------------------------------------------------------- */

function acwpg_get_price_for_current_user( $default_price, $product ) {
	$group_key = acwpg_get_user_group_key();
	if ( '' === $group_key ) {
		return $default_price; // Standard customer or guest.
	}

	$group = acwpg_get_group( $group_key );
	if ( ! $group ) {
		return $default_price;
	}

	$item_id = $product->get_id(); // Fixed price and extra discount can be set per variation.

	// 1) Fixed price: highest priority, ignores every percentage.
	$fixed_price = get_post_meta( $item_id, acwpg_meta_key( 'price', $group_key ), true );
	if ( '' !== $fixed_price && null !== $fixed_price ) {
		return $fixed_price;
	}

	if ( ! is_numeric( $default_price ) ) {
		return $default_price;
	}

	$price = (float) $default_price;

	// 2) Global discount of the group (WooCommerce > Settings > Wholesale).
	$global_percent = (float) $group['discount'];
	if ( $global_percent > 0 ) {
		$price = $price * ( 1 - ( $global_percent / 100 ) );
	}

	// 3) Extra discount for this product, applied on the already discounted price.
	$extra_percent = get_post_meta( $item_id, acwpg_meta_key( 'extra_discount', $group_key ), true );
	$extra_percent = ( '' === $extra_percent ) ? 0.0 : (float) $extra_percent;
	if ( $extra_percent > 0 ) {
		$price = $price * ( 1 - ( $extra_percent / 100 ) );
	}

	if ( $global_percent > 0 || $extra_percent > 0 ) {
		return wc_format_decimal( max( 0, $price ), wc_get_price_decimals() );
	}

	// 4) No rule configured: standard price.
	return $default_price;
}

function acwpg_override_price( $price, $product ) {
	// Leave the admin screens (product editor, lists) showing the real prices.
	if ( is_admin() && ! wp_doing_ajax() ) {
		return $price;
	}

	return acwpg_get_price_for_current_user( $price, $product );
}

// Single product price (catalogue, product page, cart, checkout, order totals).
add_filter( 'woocommerce_product_get_price', 'acwpg_override_price', 10, 2 );
add_filter( 'woocommerce_product_get_regular_price', 'acwpg_override_price', 10, 2 );
add_filter( 'woocommerce_product_variation_get_price', 'acwpg_override_price', 10, 2 );
add_filter( 'woocommerce_product_variation_get_regular_price', 'acwpg_override_price', 10, 2 );

// Price range of variable products ("from X to Y"): WooCommerce calculates it with its own dedicated filters.
add_filter( 'woocommerce_variation_prices_price', 'acwpg_override_price', 10, 2 );
add_filter( 'woocommerce_variation_prices_regular_price', 'acwpg_override_price', 10, 2 );

/**
 * WooCommerce caches the price range of variable products. Without this, a customer could be
 * served the range cached for a different group. The hash changes with the group and its discount.
 */
add_filter( 'woocommerce_get_variation_prices_hash', 'acwpg_variation_prices_hash' );
function acwpg_variation_prices_hash( $hash ) {
	$group_key = acwpg_get_user_group_key();
	if ( '' === $group_key ) {
		return $hash;
	}

	$group = acwpg_get_group( $group_key );
	if ( $group ) {
		$hash[] = 'acwpg:' . $group_key . ':' . $group['discount'];
	}
	return $hash;
}

/* -------------------------------------------------------------------------
 * 7. "Upgrade to Pro" page: WooCommerce > Wholesale Pro
 * A comparison of what the free and the Pro version include. No notices, no pop-ups.
 * ---------------------------------------------------------------------- */

add_action( 'admin_menu', 'acwpg_upgrade_menu', 99 );
function acwpg_upgrade_menu() {
	add_submenu_page(
		'woocommerce',
		__( 'Upgrade to Pro', 'wholesale-price-groups-for-woocommerce' ),
		__( 'Wholesale Pro', 'wholesale-price-groups-for-woocommerce' ),
		acwpg_cap(),
		'acwpg-upgrade',
		'acwpg_upgrade_page'
	);
}

function acwpg_upgrade_page() {
	if ( ! current_user_can( acwpg_cap() ) ) {
		return;
	}

	// Each row: label, included in the free version?  Everything is included in Pro.
	$features = array(
		array( __( 'Unlimited price groups with custom names', 'wholesale-price-groups-for-woocommerce' ), true ),
		array( __( 'Global discount for each group', 'wholesale-price-groups-for-woocommerce' ), true ),
		array( __( 'Manual assignment of customers to a group', 'wholesale-price-groups-for-woocommerce' ), true ),
		array( __( 'Fixed price and extra discount for each product and variation', 'wholesale-price-groups-for-woocommerce' ), true ),
		array( __( 'Offer start and end dates', 'wholesale-price-groups-for-woocommerce' ), false ),
		array( __( 'Quantity discounts for each group and product', 'wholesale-price-groups-for-woocommerce' ), false ),
		array( __( 'Personal prices and discounts for a single customer', 'wholesale-price-groups-for-woocommerce' ), false ),
		array( __( 'Minimum order for each group', 'wholesale-price-groups-for-woocommerce' ), false ),
		array( __( 'Allowed payment methods and shipping methods for each group', 'wholesale-price-groups-for-woocommerce' ), false ),
		array( __( 'Import and export prices with CSV', 'wholesale-price-groups-for-woocommerce' ), false ),
		array( __( 'Wholesaler registration with approval of requests', 'wholesale-price-groups-for-woocommerce' ), false ),
		array( __( 'Business fields: company name, VAT number, tax code, SDI code, PEC', 'wholesale-price-groups-for-woocommerce' ), false ),
		array( __( 'Business fields at checkout (classic and block-based checkout)', 'wholesale-price-groups-for-woocommerce' ), false ),
	);
	?>
	<div class="wrap">
		<h1><?php echo esc_html__( 'Upgrade to Pro', 'wholesale-price-groups-for-woocommerce' ); ?></h1>
		<p style="max-width:760px;"><?php echo esc_html__( 'The free version covers the basics of selling at different prices to different customers. Pro adds everything you need to manage wholesalers every day.', 'wholesale-price-groups-for-woocommerce' ); ?></p>

		<table class="widefat striped" style="max-width:760px;">
			<thead>
				<tr>
					<th><?php echo esc_html__( 'Feature', 'wholesale-price-groups-for-woocommerce' ); ?></th>
					<th style="text-align:center;width:90px;"><?php echo esc_html__( 'Free', 'wholesale-price-groups-for-woocommerce' ); ?></th>
					<th style="text-align:center;width:90px;"><?php echo esc_html__( 'Pro', 'wholesale-price-groups-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $features as $feature ) : ?>
					<tr>
						<td><?php echo esc_html( $feature[0] ); ?></td>
						<td style="text-align:center;">
							<?php if ( $feature[1] ) : ?>
								<span aria-hidden="true">✓</span><span class="screen-reader-text"><?php echo esc_html__( 'Included', 'wholesale-price-groups-for-woocommerce' ); ?></span>
							<?php else : ?>
								<span aria-hidden="true">—</span><span class="screen-reader-text"><?php echo esc_html__( 'Not included', 'wholesale-price-groups-for-woocommerce' ); ?></span>
							<?php endif; ?>
						</td>
						<td style="text-align:center;">
							<span aria-hidden="true">✓</span><span class="screen-reader-text"><?php echo esc_html__( 'Included', 'wholesale-price-groups-for-woocommerce' ); ?></span>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ( '' !== ACWPG_UPGRADE_URL ) : ?>
			<p style="margin-top:20px;">
				<a class="button button-primary button-hero" href="<?php echo esc_url( ACWPG_UPGRADE_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Get Pro', 'wholesale-price-groups-for-woocommerce' ); ?></a>
			</p>
		<?php endif; ?>
	</div>
	<?php
}

/* -------------------------------------------------------------------------
 * 8. User guide inside WordPress: WooCommerce > Wholesale guide.
 * The text lives in the "guide" folder, one file per language (guide-en.html, guide-it.html).
 * The language of WordPress is used; when there is no file for it, English is shown.
 * ---------------------------------------------------------------------- */

add_action( 'admin_menu', 'acwpg_guide_menu', 99 );
function acwpg_guide_menu() {
	add_submenu_page(
		'woocommerce',
		__( 'Wholesale guide', 'wholesale-price-groups-for-woocommerce' ),
		__( 'Wholesale guide', 'wholesale-price-groups-for-woocommerce' ),
		acwpg_cap(),
		'acwpg-guide',
		'acwpg_guide_page'
	);
}

/**
 * Path of the guide file for the current language: exact locale (it_IT), then language (it), then English.
 */
function acwpg_guide_file() {
	$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
	$locale = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $locale );
	$lang   = strtolower( substr( $locale, 0, 2 ) );
	$dir    = plugin_dir_path( ACWPG_FILE ) . 'guide/';

	foreach ( array( 'guide-' . $locale . '.html', 'guide-' . $lang . '.html', 'guide-en.html' ) as $name ) {
		if ( file_exists( $dir . $name ) ) {
			return $dir . $name;
		}
	}
	return '';
}

add_action( 'admin_enqueue_scripts', 'acwpg_guide_styles' );
function acwpg_guide_styles() {
	if ( ! isset( $_GET['page'] ) || 'acwpg-guide' !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return;
	}

	$css = '.acwpg-guide { max-width: 860px; background: #fff; border: 1px solid #dcdcde; border-radius: 4px; padding: 8px 28px 24px; font-size: 14px; line-height: 1.6; }'
		. '.acwpg-guide h2 { margin-top: 2em; padding-top: .6em; border-top: 1px solid #dcdcde; font-size: 1.4em; }'
		. '.acwpg-guide h3 { margin-top: 1.4em; }'
		. '.acwpg-guide .acwpg-toc { background: #f6f7f7; border-radius: 4px; padding: 10px 20px; }'
		. '.acwpg-guide .acwpg-toc ol { margin: 0 0 0 1em; columns: 2; }'
		. '.acwpg-guide .acwpg-note { background: #f0f6fc; border-left: 4px solid #2271b1; padding: 8px 14px; margin: 1em 0; }'
		. '.acwpg-guide .acwpg-warn { background: #fcf9e8; border-left: 4px solid #dba617; padding: 8px 14px; margin: 1em 0; }'
		. '.acwpg-guide code { background: #f0f0f1; padding: 1px 5px; }'
		. '.acwpg-guide table { border-collapse: collapse; width: 100%; margin: 1em 0; }'
		. '.acwpg-guide th, .acwpg-guide td { border: 1px solid #dcdcde; padding: 6px 10px; text-align: left; vertical-align: top; }'
		. '.acwpg-guide th { background: #f6f7f7; }'
		. '@media ( max-width: 700px ) { .acwpg-guide .acwpg-toc ol { columns: 1; } }';

	wp_register_style( 'acwpg-guide', false, array(), ACWPG_LITE_VERSION );
	wp_enqueue_style( 'acwpg-guide' );
	wp_add_inline_style( 'acwpg-guide', $css );
}

function acwpg_guide_page() {
	if ( ! current_user_can( acwpg_cap() ) ) {
		return;
	}

	$file    = acwpg_guide_file();
	$content = $file ? file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
	?>
	<div class="wrap">
		<h1><?php echo esc_html__( 'Wholesale guide', 'wholesale-price-groups-for-woocommerce' ); ?></h1>
		<div class="acwpg-guide">
			<?php
			if ( '' === $content ) {
				echo '<p>' . esc_html__( 'The guide file is missing. Please reinstall the plugin.', 'wholesale-price-groups-for-woocommerce' ) . '</p>';
			} else {
				echo wp_kses_post( $content );
			}
			?>
		</div>
	</div>
	<?php
}

} // End of the condition that keeps this version from loading together with Pro.

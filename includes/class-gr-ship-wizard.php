<?php
/**
 * The Set-up tab, four steps in the order they must be done:
 *   1. Connect GoRoute (the account that holds the plan and the labels).
 *   2. Connect MyPost Business (Australia Post's own sign-in; postage is paid there).
 *   3. The sender address, checked with Australia Post.
 *   4. Packaging, default weight, services at checkout, handling fee, payment, automation.
 */

defined( 'ABSPATH' ) || exit;

class GR_Ship_Wizard {

	public static function init(): void {
		add_action( 'admin_post_gr_ship_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_gr_ship_adopt_account', array( __CLASS__, 'adopt' ) );
	}

	private static function step( int $n, string $title, bool $done ): void {
		echo '<h2 class="gr-ship-step"><span class="gr-ship-dot' . ( $done ? ' is-done' : '' ) . '">' . ( $done ? '&#10003;' : esc_html( (string) $n ) ) . '</span> ' . esc_html( $title ) . '</h2>';
	}

	public static function render(): void {
		$back = GR_Ship_Connect::mypost_returned();
		if ( $back ) {
			echo '<div class="notice notice-' . esc_attr( 'success' === $back[0] ? 'success' : 'error' ) . '"><p>' . esc_html( $back[1] ) . '</p></div>';
		}
		$s     = GR_Ship_Settings::all();
		$ready = GR_Ship_Settings::readiness();

		// 1. GoRoute
		self::step( 1, __( 'Connect GoRoute', 'goroute-shipping-for-australia-post' ), $ready['connected'] );
		if ( $ready['connected'] ) {
			echo '<p>' . esc_html(
				sprintf(
				/* translators: %s: organisation name */
					__( 'Connected to %s.', 'goroute-shipping-for-australia-post' ),
					(string) get_option( GR_Ship_Connect::OPT_ORG, 'GoRoute' )
				)
			) . ' <a href="' . esc_url( GR_Ship_Connect::action_url( 'gr_ship_disconnect' ) ) . '">' . esc_html__( 'Disconnect', 'goroute-shipping-for-australia-post' ) . '</a></p>';
		} else {
			echo '<p>' . esc_html__( 'Sign in to GoRoute, or create a free account, and approve this store. GoRoute buys and prints the labels on your own MyPost Business account.', 'goroute-shipping-for-australia-post' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( GR_Ship_Connect::action_url( 'gr_ship_connect_start' ) ) . '">' . esc_html__( 'Connect to GoRoute', 'goroute-shipping-for-australia-post' ) . '</a></p>';
			return;
		}

		// 2. MyPost Business
		self::step( 2, __( 'Connect MyPost Business', 'goroute-shipping-for-australia-post' ), $ready['carrier'] );
		if ( $ready['carrier'] ) {
			echo '<p>' . esc_html(
				sprintf(
				/* translators: %s: account name */
					__( 'MyPost Business account: %s.', 'goroute-shipping-for-australia-post' ),
					'' !== (string) $s['carrier_account'] ? (string) $s['carrier_account'] : (string) $s['carrier_account_id']
				)
			) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Sign in with Australia Post and allow GoRoute to create labels on your MyPost Business account. Postage is charged there, at your MyPost Business prices.', 'goroute-shipping-for-australia-post' ) . '</p>';
		}
		echo '<p><a class="button' . ( $ready['carrier'] ? '' : ' button-primary' ) . '" href="' . esc_url( GR_Ship_Connect::action_url( 'gr_ship_mypost_start' ) ) . '">' . esc_html( $ready['carrier'] ? __( 'Connect another MyPost Business account', 'goroute-shipping-for-australia-post' ) : __( 'Connect MyPost Business', 'goroute-shipping-for-australia-post' ) ) . '</a> ';
		if ( ! $ready['carrier'] ) {
			echo '<a class="button" href="' . esc_url( GR_Ship_Connect::action_url( 'gr_ship_adopt_account' ) ) . '">' . esc_html__( 'I connected it already', 'goroute-shipping-for-australia-post' ) . '</a>';
		}
		echo '</p>';
		if ( ! $ready['carrier'] ) {
			return;
		}

		// 3 + 4: one form.
		$sender = $s['sender'];
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'gr_ship_save' );
		echo '<input type="hidden" name="action" value="gr_ship_save">';
		self::step( 3, __( 'The address you send from', 'goroute-shipping-for-australia-post' ), $ready['sender'] );
		echo '<table class="form-table"><tbody>';
		self::text( 'sender[name]', __( 'Contact name', 'goroute-shipping-for-australia-post' ), (string) $sender['name'], 40 );
		self::text( 'sender[business_name]', __( 'Business name', 'goroute-shipping-for-australia-post' ), (string) $sender['business_name'], 40 );
		self::text( 'sender[line1]', __( 'Street address', 'goroute-shipping-for-australia-post' ), (string) ( $sender['lines'][0] ?? '' ), 40 );
		self::text( 'sender[line2]', __( 'Address line 2', 'goroute-shipping-for-australia-post' ), (string) ( $sender['lines'][1] ?? '' ), 40 );
		self::text( 'sender[suburb]', __( 'Suburb', 'goroute-shipping-for-australia-post' ), (string) $sender['suburb'], 40 );
		echo '<tr><th><label for="gr-ship-state">' . esc_html__( 'State', 'goroute-shipping-for-australia-post' ) . '</label></th><td><select id="gr-ship-state" name="sender[state]"><option value=""></option>';
		foreach ( GR_Ship_Rules::AU_STATES as $st ) {
			echo '<option value="' . esc_attr( $st ) . '"' . selected( (string) $sender['state'], $st, false ) . '>' . esc_html( $st ) . '</option>';
		}
		echo '</select></td></tr>';
		self::text( 'sender[postcode]', __( 'Postcode', 'goroute-shipping-for-australia-post' ), (string) $sender['postcode'], 4 );
		self::text( 'sender[phone]', __( 'Phone', 'goroute-shipping-for-australia-post' ), (string) $sender['phone'], 20 );
		self::text( 'sender[email]', __( 'Email', 'goroute-shipping-for-australia-post' ), (string) $sender['email'], 50 );
		echo '</tbody></table>';

		self::step( 4, __( 'Packaging and checkout', 'goroute-shipping-for-australia-post' ), $ready['services'] && $ready['sender'] );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th>' . esc_html__( 'Packaging', 'goroute-shipping-for-australia-post' ) . '</th><td><select name="package">';
		foreach ( array_keys( GR_Ship_Rules::PACKAGES ) as $k ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( (string) $s['package'], $k, false ) . '>' . esc_html( GR_Ship_Rules::package_label( $k ) ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'Flat-rate satchels and boxes carry up to 5 kg and need no size; a heavier order goes in your own box.', 'goroute-shipping-for-australia-post' ) . '</p></td></tr>';
		$box = GR_Ship_Settings::box();
		echo '<tr><th>' . esc_html__( 'Your box (cm)', 'goroute-shipping-for-australia-post' ) . '</th><td>';
		foreach ( array(
			'length' => __( 'Length', 'goroute-shipping-for-australia-post' ),
			'width'  => __( 'Width', 'goroute-shipping-for-australia-post' ),
			'height' => __( 'Height', 'goroute-shipping-for-australia-post' ),
		) as $k => $label ) {
			echo '<label style="margin-right:1em">' . esc_html( $label ) . ' <input type="number" min="5" max="105" step="1" class="small-text" name="box[' . esc_attr( $k ) . ']" value="' . esc_attr( (string) $box[ $k ] ) . '"></label>';
		}
		echo '</td></tr>';
		self::text(
			'default_weight',
			__( 'Default parcel weight (kg)', 'goroute-shipping-for-australia-post' ),
			$s['default_weight'] ? (string) $s['default_weight'] : '',
			6,
			__( 'Used when the products in an order have no weight in WooCommerce. Australia Post prices nothing at 0 kg.', 'goroute-shipping-for-australia-post' )
		);
		echo '<tr><th>' . esc_html__( 'Services at checkout', 'goroute-shipping-for-australia-post' ) . '</th><td>';
		foreach ( GR_Ship_Rules::SERVICES as $k => $svc ) {
			echo '<label style="display:block"><input type="checkbox" name="services[]" value="' . esc_attr( $k ) . '"' . checked( in_array( $k, GR_Ship_Settings::services(), true ), true, false ) . '> ' . esc_html( $svc['title'] ) . '</label>';
		}
		echo '</td></tr>';
		self::road_only_row();
		echo '<tr><th>' . esc_html__( 'Service when the buyer chose none', 'goroute-shipping-for-australia-post' ) . '</th><td><select name="default_service">';
		foreach ( GR_Ship_Rules::SERVICES as $k => $svc ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( (string) $s['default_service'], $k, false ) . '>' . esc_html( $svc['title'] ) . '</option>';
		}
		echo '</select></td></tr>';
		self::text( 'handling_fee', __( 'Handling fee (A$, added to each rate)', 'goroute-shipping-for-australia-post' ), (string) $s['handling_fee'], 8 );
		echo '<tr><th>' . esc_html__( 'Pay for labels with', 'goroute-shipping-for-australia-post' ) . '</th><td><select name="payment_method">';
		echo '<option value="STORED_PAYMENT"' . selected( (string) $s['payment_method'], 'STORED_PAYMENT', false ) . '>' . esc_html__( 'The card stored in MyPost Business', 'goroute-shipping-for-australia-post' ) . '</option>';
		echo '<option value="CHARGE_TO_ACCOUNT"' . selected( (string) $s['payment_method'], 'CHARGE_TO_ACCOUNT', false ) . '>' . esc_html__( 'My Australia Post charge account', 'goroute-shipping-for-australia-post' ) . '</option>';
		echo '</select> <input type="text" name="charge_account" maxlength="20" placeholder="' . esc_attr__( 'Charge account number', 'goroute-shipping-for-australia-post' ) . '" value="' . esc_attr( (string) $s['charge_account'] ) . '"></td></tr>';
		echo '<tr><th>' . esc_html__( 'Automation', 'goroute-shipping-for-australia-post' ) . '</th><td>';
		echo '<label style="display:block"><input type="checkbox" name="auto_label" value="1"' . checked( (bool) $s['auto_label'], true, false ) . '> ' . esc_html__( 'Create the label automatically when an order is paid (Processing)', 'goroute-shipping-for-australia-post' ) . '</label>';
		echo '<label style="display:block"><input type="checkbox" name="complete_on_label" value="1"' . checked( (bool) $s['complete_on_label'], true, false ) . '> ' . esc_html__( 'Mark the order Completed when its label is created', 'goroute-shipping-for-australia-post' ) . '</label>';
		echo '</td></tr></tbody></table>';
		submit_button( __( 'Save', 'goroute-shipping-for-australia-post' ) );
		echo '</form>';

		if ( GR_Ship_Settings::ready() ) {
			echo '<div class="gr-ship-ready"><p><strong>' . esc_html__( 'Ready.', 'goroute-shipping-for-australia-post' ) . '</strong> '
				. esc_html__( 'Add "Australia Post (GoRoute Shipping)" to your Australian shipping zone in WooCommerce → Settings → Shipping, next to a flat rate as the fallback. Labels are made from each order, or in bulk from the Orders list.', 'goroute-shipping-for-australia-post' ) . '</p></div>';
		}
		$problem = get_option( 'gr_ship_rate_problem' );
		if ( is_array( $problem ) && ! empty( $problem['message'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html(
				sprintf(
				/* translators: 1: when, 2: the reason */
					__( 'Last checkout without an Australia Post rate (%1$s): %2$s', 'goroute-shipping-for-australia-post' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $problem['at'] ),
					(string) $problem['message']
				)
			) . '</p></div>';
		}
	}

	/** "Parcel Post only": the store's shipping classes whose products never go by Express Post. */
	private static function road_only_row(): void {
		$classes     = function_exists( 'WC' ) && WC()->shipping() ? (array) WC()->shipping()->get_shipping_classes() : array();
		$ticked      = GR_Ship_Settings::road_only_classes();
		$classes_url = admin_url( 'admin.php?page=wc-settings&tab=shipping&section=classes' );
		echo '<tr><th>' . esc_html__( 'Parcel Post only', 'goroute-shipping-for-australia-post' ) . '</th><td>';
		if ( ! $classes ) {
			echo '<p class="description">' . esc_html__( 'You have no shipping classes yet. To send some products by Parcel Post only, create a class (for example "Batteries") and give it to those products, then tick it here.', 'goroute-shipping-for-australia-post' )
				. ' <a href="' . esc_url( $classes_url ) . '">' . esc_html__( 'Shipping classes', 'goroute-shipping-for-australia-post' ) . '</a></p>';
		} else {
			foreach ( $classes as $c ) {
				if ( ! is_object( $c ) || empty( $c->term_id ) ) {
					continue;
				}
				echo '<label style="display:block"><input type="checkbox" name="road_only_classes[]" value="' . esc_attr( (string) (int) $c->term_id ) . '"' . checked( in_array( (int) $c->term_id, $ticked, true ), true, false ) . '> ' . esc_html( (string) $c->name ) . '</label>';
			}
			echo '<p class="description">' . esc_html__( 'Products in a ticked shipping class are offered Parcel Post only at checkout, never Express Post, and their labels are bought as Parcel Post. Use it for goods Australia Post carries by road only, such as loose lithium batteries. Those parcels still need Australia Post\'s "Road Transport Only" label and are lodged over the counter.', 'goroute-shipping-for-australia-post' )
				. ' <a href="' . esc_url( $classes_url ) . '">' . esc_html__( 'Shipping classes', 'goroute-shipping-for-australia-post' ) . '</a></p>';
		}
		echo '</td></tr>';
	}

	private static function text( string $name, string $label, string $value, int $max, string $help = '' ): void {
		$id = 'gr-ship-' . sanitize_title( $name );
		echo '<tr><th><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><input type="text" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" maxlength="' . esc_attr( (string) $max ) . '" value="' . esc_attr( $value ) . '">';
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	public static function adopt(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'goroute-shipping-for-australia-post' ) );
		}
		check_admin_referer( 'gr_ship_adopt_account' );
		$r = GR_Ship_Connect::adopt_account();
		GR_Ship_Admin::bounce( $r[1], $r[0] );
	}

	/** Save steps 3 and 4. Nothing is kept that Australia Post would refuse. */
	public static function save(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'goroute-shipping-for-australia-post' ) );
		}
		check_admin_referer( 'gr_ship_save' );
		$in       = function ( $key ) {
			return sanitize_text_field( wp_unslash( $_POST[ $key ] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
		};
		$raw      = (array) wp_unslash( $_POST['sender'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field sanitised below.
		$f        = function ( $k, $max ) use ( $raw ) {
			return substr( sanitize_text_field( (string) ( $raw[ $k ] ?? '' ) ), 0, $max );
		};
		$state    = strtoupper( $f( 'state', 3 ) );
		$sender   = array(
			'name'          => $f( 'name', 40 ),
			'business_name' => $f( 'business_name', 40 ),
			'lines'         => array( $f( 'line1', 40 ), $f( 'line2', 40 ) ),
			'suburb'        => $f( 'suburb', 40 ),
			'state'         => in_array( $state, GR_Ship_Rules::AU_STATES, true ) ? $state : '',
			'postcode'      => preg_replace( '/\D/', '', $f( 'postcode', 4 ) ),
			'phone'         => $f( 'phone', 20 ),
			'email'         => sanitize_email( (string) ( $raw['email'] ?? '' ) ),
		);
		$box_in   = (array) wp_unslash( $_POST['box'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cast to numbers below.
		$box      = array(
			'length' => (float) ( $box_in['length'] ?? 0 ),
			'width'  => (float) ( $box_in['width'] ?? 0 ),
			'height' => (float) ( $box_in['height'] ?? 0 ),
		);
		$services = GR_Ship_Rules::services_of( array_map( 'sanitize_key', (array) wp_unslash( $_POST['services'] ?? array() ) ) );
		$road     = GR_Ship_Rules::class_ids_of( array_map( 'absint', (array) wp_unslash( $_POST['road_only_classes'] ?? array() ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
		$def      = $in( 'default_service' );
		$pm       = 'CHARGE_TO_ACCOUNT' === $in( 'payment_method' ) ? 'CHARGE_TO_ACCOUNT' : 'STORED_PAYMENT';
		$charge   = substr( preg_replace( '/[^A-Za-z0-9]/', '', $in( 'charge_account' ) ), 0, 20 );
		$fee      = max( 0, round( (float) str_replace( ',', '.', $in( 'handling_fee' ) ), 2 ) );
		$changes  = array(
			'sender'            => $sender,
			'box'               => $box,
			'package'           => GR_Ship_Rules::package_of( $in( 'package' ) ),
			'default_weight'    => GR_Ship_Rules::weight_input( $in( 'default_weight' ) ),
			'services'          => $services,
			'default_service'   => isset( GR_Ship_Rules::SERVICES[ $def ] ) ? $def : 'parcel',
			'road_only_classes' => $road,
			'handling_fee'      => $fee,
			'payment_method'    => $pm,
			'charge_account'    => 'CHARGE_TO_ACCOUNT' === $pm ? $charge : '',
			'auto_label'        => ! empty( $_POST['auto_label'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
			'complete_on_label' => ! empty( $_POST['complete_on_label'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
		);
		GR_Ship_Settings::update( $changes );
		// Cached prices were for the old settings.
		delete_transient( GR_Ship_Plan::CACHE );

		$problems = array();
		$bp       = GR_Ship_Rules::box_problem( $box );
		if ( '' !== $bp && 'own' === $changes['package'] ) {
			$problems[] = $bp;
		}
		if ( 'CHARGE_TO_ACCOUNT' === $pm && '' === $charge ) {
			$problems[] = __( 'Enter your Australia Post charge account number, or pay with the card stored in MyPost Business.', 'goroute-shipping-for-australia-post' );
		}
		if ( ! $services ) {
			$problems[] = __( 'Choose at least one service to offer at checkout.', 'goroute-shipping-for-australia-post' );
		} elseif ( $road && ! GR_Ship_Rules::services_for( $services, true ) ) {
			$problems[] = __( 'Products in your Parcel Post only classes get no Australia Post rate at checkout while Parcel Post is not offered. Tick Parcel Post under Services at checkout.', 'goroute-shipping-for-australia-post' );
		}
		if ( '' === $sender['phone'] && '' === $sender['email'] ) {
			$problems[] = __( 'Enter a phone or an email for the sender: Australia Post needs one on every label.', 'goroute-shipping-for-australia-post' );
		}
		if ( '' !== $sender['suburb'] && '' !== $sender['state'] && 4 === strlen( $sender['postcode'] ) ) {
			$v = GR_Ship_Api::validate_address( (string) GR_Ship_Settings::get( 'carrier_account_id' ), $sender['suburb'], $sender['state'], $sender['postcode'] );
			if ( ! is_wp_error( $v ) && isset( $v['found'] ) && ! $v['found'] ) {
				$problems[] = sprintf(
					/* translators: 1: suburb, 2: state, 3: postcode */
					__( 'Australia Post does not know %1$s %2$s %3$s. Check the suburb, state and postcode.', 'goroute-shipping-for-australia-post' ),
					$sender['suburb'],
					$sender['state'],
					$sender['postcode']
				);
			}
		}
		if ( $problems ) {
			GR_Ship_Admin::bounce( __( 'Saved, but:', 'goroute-shipping-for-australia-post' ) . ' ' . implode( ' ', $problems ) );
		}
		GR_Ship_Admin::bounce( __( 'Saved.', 'goroute-shipping-for-australia-post' ), 'success' );
	}
}

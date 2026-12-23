<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce on the Essentials dashboard: sales, orders, average order, items sold, a 30-day revenue chart,
 * best sellers, and orders and stock that need attention.
 *
 * Reads WooCommerce's own analytics tables (wc_order_stats, wc_order_product_lookup) when they exist, which is
 * how WooCommerce Analytics counts too: paid orders only (processing, completed, on hold), refunds subtracted.
 * Falls back to the order tables (HPOS or posts) on stores where Analytics is switched off. Cached for 15
 * minutes and cleared when an order changes.
 */
final class CE_Shop {

	const STATUSES = [ 'wc-processing', 'wc-completed', 'wc-on-hold' ];
	const CACHE    = 'ce_shop_insights';

	static function on() {
		return class_exists( 'WooCommerce' ) && ( current_user_can( 'view_woocommerce_reports' ) || current_user_can( 'manage_woocommerce' ) );
	}

	static function init() {
		foreach ( [ 'woocommerce_new_order', 'woocommerce_order_status_changed', 'woocommerce_order_refunded', 'woocommerce_delete_order', 'woocommerce_analytics_update_order_stats' ] as $h ) {
			add_action( $h, [ __CLASS__, 'bust' ] );
		}
	}

	static function bust() {
		delete_transient( self::CACHE );
	}

	private static function has_table( $t ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t; // phpcs:ignore
	}

	/** 60 daily values, oldest first, from rows of (d, n). */
	private static function days( $rows, $now, $float = false ) {
		$map = [];
		foreach ( (array) $rows as $r ) {
			$map[ $r->d ] = $float ? (float) $r->n : (int) $r->n;
		}
		$out = [];
		for ( $i = 59; $i >= 0; $i-- ) {
			$out[] = $map[ gmdate( 'Y-m-d', $now - $i * DAY_IN_SECONDS ) ] ?? 0;
		}
		return $out;
	}

	static function data() {
		$c = get_transient( self::CACHE );
		if ( is_array( $c ) && 1 === ( $c['v'] ?? 0 ) ) {
			return $c;
		}
		global $wpdb;
		$now  = current_time( 'timestamp' );
		$from = gmdate( 'Y-m-d 00:00:00', $now - 59 * DAY_IN_SECONDS );
		$st   = implode( ',', array_map( function ( $s ) use ( $wpdb ) {
			return $wpdb->prepare( '%s', $s );
		}, self::STATUSES ) );
		$c    = [ 'v' => 1, 'source' => '', 'top' => [] ];
		$os   = $wpdb->prefix . 'wc_order_stats';
		if ( self::has_table( $os ) ) {
			$c['source']  = 'analytics';
			$c['revenue'] = self::days( $wpdb->get_results( $wpdb->prepare( "SELECT DATE(date_created) d, SUM(total_sales) n FROM $os WHERE status IN ($st) AND date_created >= %s GROUP BY d", $from ) ), $now, true ); // phpcs:ignore
			$c['orders']  = self::days( $wpdb->get_results( $wpdb->prepare( "SELECT DATE(date_created) d, COUNT(*) n FROM $os WHERE parent_id = 0 AND status IN ($st) AND date_created >= %s GROUP BY d", $from ) ), $now ); // phpcs:ignore
			$c['items']   = self::days( $wpdb->get_results( $wpdb->prepare( "SELECT DATE(date_created) d, SUM(num_items_sold) n FROM $os WHERE status IN ($st) AND date_created >= %s GROUP BY d", $from ) ), $now ); // phpcs:ignore
			$c['customers_new'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT customer_id) FROM $os WHERE parent_id = 0 AND status IN ($st) AND returning_customer = 0 AND date_created >= %s", gmdate( 'Y-m-d 00:00:00', $now - 29 * DAY_IN_SECONDS ) ) ); // phpcs:ignore
			$pl = $wpdb->prefix . 'wc_order_product_lookup';
			if ( self::has_table( $pl ) ) {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT l.product_id id, SUM(l.product_qty) qty, SUM(l.product_net_revenue) rev FROM $pl l INNER JOIN $os s ON s.order_id = l.order_id WHERE s.status IN ($st) AND l.date_created >= %s GROUP BY l.product_id ORDER BY rev DESC LIMIT 5", gmdate( 'Y-m-d 00:00:00', $now - 29 * DAY_IN_SECONDS ) ) ); // phpcs:ignore
				foreach ( (array) $rows as $r ) {
					$c['top'][] = [ 'id' => (int) $r->id, 'name' => get_the_title( (int) $r->id ) ?: '#' . (int) $r->id, 'qty' => (int) $r->qty, 'rev' => (float) $r->rev ];
				}
			}
		} else {
			// No Analytics tables: read the orders themselves.
			$hpos = self::has_table( $wpdb->prefix . 'wc_orders' ) && 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' );
			if ( $hpos ) {
				$t            = $wpdb->prefix . 'wc_orders';
				$c['source']  = 'orders';
				$c['revenue'] = self::days( $wpdb->get_results( $wpdb->prepare( "SELECT DATE(date_created_gmt) d, SUM(total_amount) n FROM $t WHERE type = 'shop_order' AND status IN ($st) AND date_created_gmt >= %s GROUP BY d", $from ) ), $now, true ); // phpcs:ignore
				$c['orders']  = self::days( $wpdb->get_results( $wpdb->prepare( "SELECT DATE(date_created_gmt) d, COUNT(*) n FROM $t WHERE type = 'shop_order' AND status IN ($st) AND date_created_gmt >= %s GROUP BY d", $from ) ), $now ); // phpcs:ignore
			} else {
				$c['source']  = 'orders';
				$c['revenue'] = self::days( $wpdb->get_results( $wpdb->prepare( "SELECT DATE(p.post_date) d, SUM(CAST(m.meta_value AS DECIMAL(19,4))) n FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_order_total' WHERE p.post_type = 'shop_order' AND p.post_status IN ($st) AND p.post_date >= %s GROUP BY d", $from ) ), $now, true ); // phpcs:ignore
				$c['orders']  = self::days( $wpdb->get_results( $wpdb->prepare( "SELECT DATE(post_date) d, COUNT(*) n FROM {$wpdb->posts} WHERE post_type = 'shop_order' AND post_status IN ($st) AND post_date >= %s GROUP BY d", $from ) ), $now ); // phpcs:ignore
			}
		}
		// Needs attention: orders to fulfil, stock running out.
		$c['processing'] = function_exists( 'wc_orders_count' ) ? (int) wc_orders_count( 'processing' ) : 0;
		$ml              = $wpdb->prefix . 'wc_product_meta_lookup';
		if ( self::has_table( $ml ) ) {
			$low          = max( 0, (int) get_option( 'woocommerce_notify_low_stock_amount', 2 ) );
			$c['out']     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $ml l INNER JOIN {$wpdb->posts} p ON p.ID = l.product_id AND p.post_status = 'publish' WHERE l.stock_status = 'outofstock'" ); // phpcs:ignore
			$c['low']     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $ml l INNER JOIN {$wpdb->posts} p ON p.ID = l.product_id AND p.post_status = 'publish' WHERE l.stock_status = 'instock' AND l.stock_quantity IS NOT NULL AND l.stock_quantity <= %d", $low ) ); // phpcs:ignore
		}
		set_transient( self::CACHE, $c, 15 * MINUTE_IN_SECONDS );
		return $c;
	}

	/** The orders list, in whichever place this store keeps its orders. */
	private static function orders_url() {
		$new = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		return admin_url( $new ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order' );
	}

	static function money( $v, $decimals = null ) {
		if ( null === $decimals ) {
			$decimals = abs( $v ) >= 100 ? 0 : ( function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2 );
		}
		if ( function_exists( 'wc_price' ) ) {
			return html_entity_decode( wp_strip_all_tags( wc_price( $v, [ 'decimals' => $decimals ] ) ), ENT_QUOTES, 'UTF-8' );
		}
		return number_format_i18n( $v, $decimals );
	}

	/** Items for the dashboard's "Needs your attention". */
	static function attention() {
		if ( ! self::on() ) {
			return [];
		}
		$c = self::data();
		$a = [];
		if ( ! empty( $c['processing'] ) ) {
			/* translators: %d: a number */
			$a[] = [ 'warn', 'package', sprintf( _n( '%d order is waiting to be fulfilled.', '%d orders are waiting to be fulfilled.', $c['processing'], 'cooper-essentials' ), $c['processing'] ), admin_url( 'admin.php?page=wc-orders&status=wc-processing' ), 'Fulfill' ];
		}
		if ( ! empty( $c['out'] ) ) {
			/* translators: %d: a number */
			$a[] = [ 'warn', 'package-x', sprintf( _n( '%d product is out of stock.', '%d products are out of stock.', $c['out'], 'cooper-essentials' ), $c['out'] ), admin_url( 'edit.php?post_type=product&stock_status=outofstock' ), 'Restock' ];
		}
		if ( ! empty( $c['low'] ) ) {
			/* translators: %d: a number */
			$a[] = [ 'info', 'package', sprintf( _n( '%d product is running low.', '%d products are running low.', $c['low'], 'cooper-essentials' ), $c['low'] ), admin_url( 'edit.php?post_type=product&stock_status=instock' ), 'Check' ];
		}
		return $a;
	}

	/** A 30-day revenue chart: one bar a day, a light bar for the same day a month earlier, values on hover. */
	private static function chart( $series ) {
		$cur  = array_slice( $series, -30 );
		$prev = array_slice( $series, 0, 30 );
		$max  = max( 1, max( $cur ), max( $prev ) );
		$w    = 720;
		$h    = 180;
		$pw   = $w - 52; // plot width; the gutter on the right holds the scale
		$step = $pw / 30;
		$bw   = max( 4, $step - 6 );
		$now  = current_time( 'timestamp' );
		$svg  = '<svg class="ce-shop__chart" viewBox="0 0 ' . $w . ' ' . ( $h + 22 ) . '" role="img" aria-label="Revenue per day for the last 30 days">';
		foreach ( [ 0.5, 1 ] as $g ) {
			$y    = round( $h - $g * ( $h - 4 ), 1 );
			$svg .= '<line class="g" x1="0" x2="' . $pw . '" y1="' . $y . '" y2="' . $y . '"/><text class="gl" x="' . $w . '" y="' . ( $y + 4 ) . '" text-anchor="end">' . esc_html( self::money( $max * $g, 0 ) ) . '</text>';
		}
		foreach ( $cur as $i => $v ) {
			$x    = round( $i * $step + ( $step - $bw ) / 2, 1 );
			$pb   = $prev[ $i ] ? max( 2, round( $prev[ $i ] / $max * ( $h - 4 ) ) ) : 0;
			$bh   = $v ? max( 3, round( $v / $max * ( $h - 4 ) ) ) : 0;
			$day  = date_i18n( 'D j M', $now - ( 29 - $i ) * DAY_IN_SECONDS );
			$svg .= '<g class="d"><title>' . esc_html( $day . ': ' . self::money( $v ) . ' · a month earlier ' . self::money( $prev[ $i ] ) ) . '</title><rect class="hit" x="' . round( $i * $step, 1 ) . '" y="0" width="' . round( $step, 1 ) . '" height="' . $h . '"/>';
			if ( $pb ) {
				$svg .= '<rect class="p" x="' . $x . '" y="' . ( $h - $pb ) . '" width="' . round( $bw, 1 ) . '" height="' . $pb . '" rx="3"/>';
			}
			$svg .= $bh ? '<rect class="c" x="' . ( $x + 2 ) . '" y="' . ( $h - $bh ) . '" width="' . round( $bw - 4, 1 ) . '" height="' . $bh . '" rx="3"/>' : '<rect class="z" x="' . $x . '" y="' . ( $h - 1 ) . '" width="' . round( $bw, 1 ) . '" height="1"/>';
			$svg .= '</g>';
		}
		$svg .= '<text class="gl" x="0" y="' . ( $h + 18 ) . '">' . esc_html( date_i18n( 'j M', $now - 29 * DAY_IN_SECONDS ) ) . '</text><text class="gl" x="' . $pw . '" y="' . ( $h + 18 ) . '" text-anchor="end">Today</text>';
		return $svg . '</svg>';
	}

	static function section() {
		if ( ! self::on() ) {
			return;
		}
		$c    = self::data();
		$rev  = $c['revenue'] ?? array_fill( 0, 60, 0 );
		$ord  = $c['orders'] ?? array_fill( 0, 60, 0 );
		$r30  = array_sum( array_slice( $rev, -30 ) );
		$o30  = array_sum( array_slice( $ord, -30 ) );
		$rp   = array_sum( array_slice( $rev, 0, 30 ) );
		$op   = array_sum( array_slice( $ord, 0, 30 ) );
		$aov  = array_map( function ( $r, $o ) {
			return $o ? $r / $o : 0;
		}, $rev, $ord );
		$reports = admin_url( 'admin.php?page=wc-admin&path=/analytics/overview' );
		echo '<h3 class="ce-dash__sec ce-shop__sec">' . CE::icon( 'shopping-bag' ) . 'Store · last 30 days</h3><div class="ce-dash__tiles">'; // phpcs:ignore
		CE_Home::tile( 'Revenue', $rev, admin_url( 'admin.php?page=wc-admin&path=/analytics/revenue' ), [ __CLASS__, 'money' ] );
		CE_Home::tile( 'Orders', $ord, self::orders_url() );
		// Average order value: this month's revenue ÷ orders, compared with the month before.
		CE_Home::tile( 'Average order', $aov, $reports, [ __CLASS__, 'money' ], [ $o30 ? $r30 / $o30 : 0, $op ? $rp / $op : 0 ] );
		if ( isset( $c['items'] ) ) {
			CE_Home::tile( 'Items sold', $c['items'], admin_url( 'admin.php?page=wc-admin&path=/analytics/products' ) );
		}
		echo '</div><div class="ce-dash__cols ce-shop">';
		CE_Home::card( 'Revenue per day', $reports, 'Analytics' );
		echo '<div class="ce-shop__legend"><span><i class="c"></i>Last 30 days · ' . esc_html( self::money( $r30 ) ) . '</span><span><i class="p"></i>The 30 days before · ' . esc_html( self::money( $rp ) ) . '</span></div>';
		echo '<div class="ce-shop__plot">' . self::chart( $rev ) . '</div>'; // phpcs:ignore
		echo '<details class="ce-shop__table"><summary>Show as a table</summary><div class="ce-shop__scroll"><table><thead><tr><th scope="col">Day</th><th scope="col">Revenue</th><th scope="col">Orders</th></tr></thead><tbody>';
		$now = current_time( 'timestamp' );
		for ( $k = 59; $k >= 30; $k-- ) { // newest first
			echo '<tr><td>' . esc_html( date_i18n( 'D j M', $now - ( 59 - $k ) * DAY_IN_SECONDS ) ) . '</td><td>' . esc_html( self::money( $rev[ $k ] ) ) . '</td><td>' . esc_html( number_format_i18n( $ord[ $k ] ) ) . '</td></tr>';
		}
		echo '</tbody></table></div></details></section>';
		CE_Home::card( 'Best sellers', admin_url( 'admin.php?page=wc-admin&path=/analytics/products' ), 'All products' );
		if ( ! $c['top'] ) {
			echo '<p class="ce-dash__empty">' . ( 'analytics' === $c['source'] ? 'No sales in the last 30 days yet.' : 'Best sellers need WooCommerce Analytics, which is switched off on this store.' ) . '</p>';
		} else {
			$max = max( 0.01, $c['top'][0]['rev'] );
			echo '<ol class="ce-shop__top">';
			foreach ( $c['top'] as $p ) {
				/* translators: %s: a number */
				echo '<li><a href="' . esc_url( get_edit_post_link( $p['id'] ) ?: '#' ) . '"><span class="ce-shop__tn">' . esc_html( $p['name'] ) . '</span><span class="ce-shop__tv">' . esc_html( self::money( $p['rev'] ) ) . '</span><span class="ce-shop__tq">' . esc_html( sprintf( _n( '%s sold', '%s sold', $p['qty'], 'cooper-essentials' ), number_format_i18n( $p['qty'] ) ) ) . '</span><span class="ce-shop__bar" aria-hidden="true"><i style="width:' . esc_attr( round( $p['rev'] / $max * 100, 1 ) ) . '%"></i></span></a></li>';
			}
			echo '</ol>';
		}
		if ( isset( $c['customers_new'] ) ) {
			/* translators: %s: a number */
			echo '<p class="ce-shop__foot">' . esc_html( sprintf( _n( '%s new customer this month.', '%s new customers this month.', $c['customers_new'], 'cooper-essentials' ), number_format_i18n( $c['customers_new'] ) ) ) . '</p>';
		}
		echo '</section></div>';
	}
}

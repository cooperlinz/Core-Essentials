<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Essentials UI+: WooCommerce's Edit product screen in the Essentials look. Presentation only: every product field
 * is WooCommerce's own. (The Plugin Store that used to live here was discontinued in 2.5.0; Add Plugins is
 * WordPress's own screen again.)
 */
class CE_Store {

	static function init( $o ) {
		if ( ! empty( $o['product_editor'] ) ) {
			add_action( 'load-post.php', [ __CLASS__, 'product' ] );
			add_action( 'load-post-new.php', [ __CLASS__, 'product' ] );
		}
	}

	/* ----------------------------------------------------------- product editor */

	static function product() {
		global $typenow;
		$pt = $typenow ?: ( isset( $_GET['post_type'] ) ? sanitize_key( $_GET['post_type'] ) : '' ); // phpcs:ignore
		if ( ! $pt && isset( $_GET['post'] ) ) { // phpcs:ignore
			$pt = get_post_type( (int) $_GET['post'] ); // phpcs:ignore
		}
		if ( 'product' !== $pt || ( function_exists( 'use_block_editor_for_post_type' ) && use_block_editor_for_post_type( 'product' ) ) ) {
			return; // WooCommerce's classic product screen only; a block-based product editor keeps its own look
		}
		add_filter( 'admin_body_class', function ( $c ) {
			return $c . ' ce-product';
		} );
		add_action( 'admin_enqueue_scripts', function () {
			CE::base_assets();
			wp_enqueue_style( 'ce-product', CE::asset( 'css/product.css' ), [ 'ce-admin' ], CE_VERSION );
			wp_enqueue_script( 'ce-product', CE::asset( 'js/product.js' ), [], CE_VERSION, true );
			wp_add_inline_script( 'ce-product', 'window.CE_PRODUCT=' . wp_json_encode( [
				'list'  => admin_url( 'edit.php?post_type=product' ),
				'back'  => CE::icon( 'arrow-left' ),
				'icons' => [ 'package' => CE::icon( 'package' ) ],
			] ) . ';', 'before' );
		} );
	}
}

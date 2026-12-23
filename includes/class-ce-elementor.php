<?php
/**
 * Elementor support for Form Builder: a "Core Form" widget in its own "Core Essentials" category.
 *
 * Nothing here runs unless Elementor is active: these hooks only fire inside Elementor. The widget class
 * extends Elementor's own, so it is loaded only when Elementor asks for widgets.
 */
defined( 'ABSPATH' ) || exit;

final class CE_Elementor {

	const CATEGORY = 'core-essentials';

	static function init() {
		add_action( 'elementor/elements/categories_registered', [ __CLASS__, 'category' ] );
		add_action( 'elementor/widgets/register', [ __CLASS__, 'register' ] );
		// The editor draws widgets after the page has loaded, so the form's style and script must be ready beforehand.
		add_action( 'elementor/frontend/after_register_styles', [ 'CE_Forms', 'register_assets' ] );
		add_action( 'elementor/frontend/after_register_scripts', [ 'CE_Forms', 'register_assets' ] );
		add_action( 'elementor/preview/enqueue_styles', [ __CLASS__, 'preview_assets' ] );
	}

	static function category( $manager ) {
		$manager->add_category( self::CATEGORY, [ 'title' => 'Core Essentials', 'icon' => 'eicon-form-horizontal' ] );
	}

	static function register( $widgets ) {
		if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
			return;
		}
		require_once __DIR__ . '/class-ce-elementor-form.php';
		$widgets->register( new CE_Elementor_Form() );
	}

	/** In the editor's preview, load the form style and script up front so a newly added widget works at once. */
	static function preview_assets() {
		CE_Forms::register_assets();
		wp_enqueue_style( 'ce-front' );
		wp_enqueue_script( 'ce-forms' );
	}

	/** Forms for the widget's picker: id => title, paused ones marked. */
	static function forms() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT id, title, status FROM ' . CE::t( 'forms' ) . ' ORDER BY title' ); // phpcs:ignore
		$out  = [];
		foreach ( (array) $rows as $r ) {
			$out[ (string) (int) $r->id ] = ( '' !== trim( (string) $r->title ) ? $r->title : 'Form #' . (int) $r->id ) . ( 'active' !== $r->status ? ' (paused)' : '' );
		}
		return $out;
	}
}

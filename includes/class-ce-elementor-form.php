<?php
/**
 * The "Core Form" Elementor widget: places a Form Builder form and styles it for this page.
 *
 * The form itself (fields, emails, captcha, entries) stays in Form Builder; everything here is look and layout,
 * saved with the page by Elementor, so the same form can look different on every page.
 */
defined( 'ABSPATH' ) || exit;

use Elementor\Controls_Manager;
use Elementor\Group_Control_Border;
use Elementor\Group_Control_Box_Shadow;
use Elementor\Group_Control_Typography;

class CE_Elementor_Form extends \Elementor\Widget_Base {

	public function get_name() {
		return 'ce-form';
	}

	public function get_title() {
		return 'Core Form';
	}

	public function get_icon() {
		return 'eicon-form-horizontal';
	}

	public function get_categories() {
		return [ CE_Elementor::CATEGORY, 'general' ];
	}

	public function get_keywords() {
		return [ 'form', 'contact', 'core essentials', 'cooper', 'signup', 'enquiry' ];
	}

	public function get_style_depends() {
		return [ 'ce-front' ];
	}

	public function get_script_depends() {
		return [ 'ce-forms' ];
	}

	/** The form can be paused or changed in Form Builder at any time, so Elementor must not cache its markup. */
	protected function is_dynamic_content(): bool {
		return true;
	}

	/** Every text-like field, each part prefixed with the widget's wrapper as Elementor requires. */
	private static function fields( $suffix = '' ) {
		$t = [ 'input[type=text]', 'input[type=email]', 'input[type=tel]', 'input[type=url]', 'input[type=number]', 'input[type=date]', 'select', 'textarea' ];
		return implode( ',', array_map( function ( $x ) use ( $suffix ) {
			return '{{WRAPPER}} .ce-f ' . $x . $suffix;
		}, $t ) );
	}

	protected function register_controls() {
		$forms = CE_Elementor::forms();

		/* ================================================================ content */
		$this->start_controls_section( 'sec_form', [ 'label' => 'Form' ] );
		if ( $forms ) {
			$this->add_control( 'form_id', [
				'label'   => 'Form',
				'type'    => Controls_Manager::SELECT,
				'options' => [ '' => 'Choose a form…' ] + $forms,
				'default' => (string) array_key_first( $forms ),
			] );
		}
		$this->add_control( 'form_note', [
			'type'            => Controls_Manager::RAW_HTML,
			'raw'             => $forms
				? 'Fields, emails, captcha and entries are set in <a href="' . esc_url( CE::url( 'ce-forms' ) ) . '" target="_blank">Form Builder</a>. The look below is saved with this page only.'
				: '<strong>No forms yet.</strong> <a href="' . esc_url( CE::url( 'ce-forms', [ 'action' => 'edit', 'id' => 0 ] ) ) . '" target="_blank">Create one in Form Builder</a>, then reload the editor.',
			'content_classes' => 'elementor-descriptor',
		] );
		$this->add_control( 'theme', [
			'label'   => 'Starting look',
			'type'    => Controls_Manager::SELECT,
			'options' => [ '' => 'As set in Form Builder', 'inherit' => 'Match the theme', 'light' => 'Light panel', 'dark' => 'Dark panel', 'blue' => 'Midnight blue', 'glass' => 'Glass' ],
			'default' => '',
			'description' => 'The style controls refine this.',
		] );
		$this->add_control( 'button_text', [
			'label'       => 'Button text',
			'type'        => Controls_Manager::TEXT,
			'placeholder' => 'As set in Form Builder',
			'dynamic'     => [ 'active' => true ],
		] );
		$this->add_control( 'hide_labels', [
			'label'        => 'Labels',
			'type'         => Controls_Manager::SWITCHER,
			'label_on'     => 'Hide',
			'label_off'    => 'Show',
			'return_value' => 'yes',
			'description'  => 'Hidden labels are still read out by screen readers. Add placeholders in Form Builder so people know what to type.',
			'selectors'    => [ '{{WRAPPER}} .ce-f__label' => 'position:absolute!important;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;margin:0' ],
		] );
		$this->add_control( 'hide_req', [
			'label'        => 'Required marks (*)',
			'type'         => Controls_Manager::SWITCHER,
			'label_on'     => 'Hide',
			'label_off'    => 'Show',
			'return_value' => 'yes',
			'selectors'    => [ '{{WRAPPER}} .ce-f__req' => 'display:none' ],
		] );
		$this->add_control( 'preview_msg', [
			'label'       => 'Preview a message',
			'type'        => Controls_Manager::SELECT,
			'options'     => [ '' => 'None', 'ok' => 'Success', 'bad' => 'Error' ],
			'default'     => '',
			'description' => 'Editor only, so you can style messages. Visitors never see it.',
			'separator'   => 'before',
		] );
		$this->end_controls_section();

		/* ================================================================ style: form */
		$this->start_controls_section( 'sec_box', [ 'label' => 'Form', 'tab' => Controls_Manager::TAB_STYLE ] );
		$this->add_control( 'accent', [
			'label'       => 'Accent color',
			'type'        => Controls_Manager::COLOR,
			'description' => 'Focus rings, checkmarks and the button, unless you color those below.',
			'selectors'   => [ '{{WRAPPER}} .ce-f' => '--f-accent: {{VALUE}}' ],
		] );
		$this->add_control( 'box_text', [
			'label'     => 'Text color',
			'type'      => Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .ce-f' => 'color: {{VALUE}}' ],
		] );
		$this->add_control( 'box_bg', [
			'label'     => 'Background',
			'type'      => Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .ce-f' => 'background: {{VALUE}}' ],
		] );
		$this->add_group_control( Group_Control_Typography::get_type(), [ 'name' => 'box_type', 'selector' => '{{WRAPPER}} .ce-f' ] );
		$this->add_responsive_control( 'box_width', [
			'label'      => 'Maximum width',
			'type'       => Controls_Manager::SLIDER,
			'size_units' => [ 'px', '%', 'em', 'rem', 'vw' ],
			'range'      => [ 'px' => [ 'min' => 200, 'max' => 1400 ] ],
			'selectors'  => [ '{{WRAPPER}} .ce-f' => 'max-width: {{SIZE}}{{UNIT}}' ],
		] );
		$this->add_responsive_control( 'box_align', [
			'label'     => 'Position',
			'type'      => Controls_Manager::CHOOSE,
			'options'   => [
				'left'   => [ 'title' => 'Left', 'icon' => 'eicon-h-align-left' ],
				'center' => [ 'title' => 'Center', 'icon' => 'eicon-h-align-center' ],
				'right'  => [ 'title' => 'Right', 'icon' => 'eicon-h-align-right' ],
			],
			'selectors_dictionary' => [ 'left' => 'margin-left:0;margin-right:auto', 'center' => 'margin-left:auto;margin-right:auto', 'right' => 'margin-left:auto;margin-right:0' ],
			'selectors' => [ '{{WRAPPER}} .ce-f' => '{{VALUE}}' ],
		] );
		$this->add_responsive_control( 'box_pad', [
			'label'      => 'Padding',
			'type'       => Controls_Manager::DIMENSIONS,
			'size_units' => [ 'px', 'em', 'rem', '%' ],
			'selectors'  => [ '{{WRAPPER}} .ce-f' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}}' ],
		] );
		$this->add_group_control( Group_Control_Border::get_type(), [ 'name' => 'box_border', 'selector' => '{{WRAPPER}} .ce-f' ] );
		$this->add_responsive_control( 'box_radius', [
			'label'      => 'Corner radius',
			'type'       => Controls_Manager::DIMENSIONS,
			'size_units' => [ 'px', '%', 'em' ],
			'selectors'  => [ '{{WRAPPER}} .ce-f' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}}' ],
		] );
		$this->add_group_control( Group_Control_Box_Shadow::get_type(), [ 'name' => 'box_shadow', 'selector' => '{{WRAPPER}} .ce-f' ] );
		$this->add_control( 'gaps_h', [ 'label' => 'Spacing', 'type' => Controls_Manager::HEADING, 'separator' => 'before' ] );
		$this->add_responsive_control( 'row_gap', [
			'label'      => 'Between rows',
			'type'       => Controls_Manager::SLIDER,
			'size_units' => [ 'px', 'em', 'rem' ],
			'range'      => [ 'px' => [ 'min' => 0, 'max' => 60 ] ],
			'selectors'  => [ '{{WRAPPER}} .ce-f' => '--f-row-gap: {{SIZE}}{{UNIT}}' ],
		] );
		$this->add_responsive_control( 'col_gap', [
			'label'       => 'Between side-by-side fields',
			'type'        => Controls_Manager::SLIDER,
			'size_units'  => [ 'px', 'em', 'rem' ],
			'range'       => [ 'px' => [ 'min' => 0, 'max' => 60 ] ],
			'description' => 'For fields set to half or a third of the width in Form Builder.',
			'selectors'   => [ '{{WRAPPER}} .ce-f' => '--f-col-gap: {{SIZE}}{{UNIT}}' ],
		] );
		$this->end_controls_section();

		/* ================================================================ style: labels */
		$this->start_controls_section( 'sec_labels', [ 'label' => 'Labels', 'tab' => Controls_Manager::TAB_STYLE, 'condition' => [ 'hide_labels!' => 'yes' ] ] );
		$this->add_control( 'label_color', [
			'label'     => 'Color',
			'type'      => Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .ce-f__label' => 'color: {{VALUE}}' ],
		] );
		$this->add_group_control( Group_Control_Typography::get_type(), [ 'name' => 'label_type', 'selector' => '{{WRAPPER}} .ce-f__label' ] );
		$this->add_responsive_control( 'label_space', [
			'label'      => 'Space below',
			'type'       => Controls_Manager::SLIDER,
			'size_units' => [ 'px', 'em' ],
			'range'      => [ 'px' => [ 'min' => 0, 'max' => 30 ] ],
			'selectors'  => [ '{{WRAPPER}} .ce-f__label' => 'margin-bottom: {{SIZE}}{{UNIT}}' ],
		] );
		$this->add_control( 'req_color', [
			'label'     => 'Required mark color',
			'type'      => Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .ce-f__req' => 'color: {{VALUE}}' ],
			'condition' => [ 'hide_req!' => 'yes' ],
		] );
		$this->end_controls_section();

		/* ================================================================ style: fields */
		$this->start_controls_section( 'sec_fields', [ 'label' => 'Fields', 'tab' => Controls_Manager::TAB_STYLE ] );
		$this->add_group_control( Group_Control_Typography::get_type(), [ 'name' => 'field_type', 'selector' => self::fields() ] );
		$this->add_control( 'ph_color', [
			'label'     => 'Placeholder color',
			'type'      => Controls_Manager::COLOR,
			'selectors' => [ '{{WRAPPER}} .ce-f ::placeholder' => 'color: {{VALUE}};opacity:1' ],
		] );
		$this->add_responsive_control( 'field_pad', [
			'label'      => 'Padding',
			'type'       => Controls_Manager::DIMENSIONS,
			'size_units' => [ 'px', 'em', 'rem' ],
			'selectors'  => [ self::fields() => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}}' ],
		] );
		$this->add_responsive_control( 'field_h', [
			'label'      => 'Minimum height',
			'type'       => Controls_Manager::SLIDER,
			'size_units' => [ 'px', 'em' ],
			'range'      => [ 'px' => [ 'min' => 28, 'max' => 90 ] ],
			'description'=> 'Keep at least 44px so fields are easy to tap.',
			'selectors'  => [ self::fields() => 'min-height: {{SIZE}}{{UNIT}}' ],
		] );
		$this->add_responsive_control( 'area_h', [
			'label'      => 'Message box height',
			'type'       => Controls_Manager::SLIDER,
			'size_units' => [ 'px', 'em' ],
			'range'      => [ 'px' => [ 'min' => 60, 'max' => 400 ] ],
			'selectors'  => [ '{{WRAPPER}} .ce-f textarea' => 'min-height: {{SIZE}}{{UNIT}}' ],
		] );
		$this->add_responsive_control( 'field_radius', [
			'label'      => 'Corner radius',
			'type'       => Controls_Manager::DIMENSIONS,
			'size_units' => [ 'px', '%', 'em' ],
			'selectors'  => [ self::fields() => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}}' ],
		] );
		$this->add_control( 'field_bw', [
			'label'      => 'Border width',
			'type'       => Controls_Manager::SLIDER,
			'size_units' => [ 'px' ],
			'range'      => [ 'px' => [ 'min' => 0, 'max' => 6 ] ],
			'selectors'  => [ self::fields() => 'border-width: {{SIZE}}{{UNIT}};border-style:solid' ],
		] );
		$this->start_controls_tabs( 'field_tabs' );
		$this->start_controls_tab( 'field_normal', [ 'label' => 'Normal' ] );
		$this->add_control( 'field_color', [ 'label' => 'Text', 'type' => Controls_Manager::COLOR, 'selectors' => [ self::fields() => 'color: {{VALUE}}' ] ] );
		$this->add_control( 'field_bg', [ 'label' => 'Background', 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .ce-f' => '--f-bg: {{VALUE}}' ] ] );
		$this->add_control( 'field_line', [ 'label' => 'Border', 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .ce-f' => '--f-line: {{VALUE}}' ] ] );
		$this->add_group_control( Group_Control_Box_Shadow::get_type(), [ 'name' => 'field_shadow', 'selector' => self::fields() ] );
		$this->end_controls_tab();
		$this->start_controls_tab( 'field_focus', [ 'label' => 'Focus' ] );
		$this->add_control( 'field_fbg', [ 'label' => 'Background', 'type' => Controls_Manager::COLOR, 'selectors' => [ self::fields( ':focus' ) => 'background: {{VALUE}}' ] ] );
		$this->add_control( 'field_fline', [ 'label' => 'Border and ring', 'type' => Controls_Manager::COLOR, 'selectors' => [ self::fields( ':focus' ) => 'border-color: {{VALUE}};outline-color: {{VALUE}}' ] ] );
		$this->add_control( 'field_ring', [
			'label'        => 'Focus ring',
			'type'         => Controls_Manager::SWITCHER,
			'label_on'     => 'Hide',
			'label_off'    => 'Show',
			'return_value' => 'yes',
			'description'  => 'If you hide it, give focused fields a clearly different border or background so keyboard users can see where they are.',
			'selectors'    => [ self::fields( ':focus' ) => 'outline:none' ],
		] );
		$this->add_group_control( Group_Control_Box_Shadow::get_type(), [ 'name' => 'field_fshadow', 'selector' => self::fields( ':focus' ) ] );
		$this->end_controls_tab();
		$this->end_controls_tabs();
		$this->end_controls_section();

		/* ================================================================ style: choices */
		$this->start_controls_section( 'sec_opts', [ 'label' => 'Choices and consent', 'tab' => Controls_Manager::TAB_STYLE ] );
		$this->add_control( 'opt_color', [ 'label' => 'Color', 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .ce-f__opt' => 'color: {{VALUE}}' ] ] );
		$this->add_group_control( Group_Control_Typography::get_type(), [ 'name' => 'opt_type', 'selector' => '{{WRAPPER}} .ce-f__opt' ] );
		$this->add_control( 'opt_tick', [ 'label' => 'Checkmark color', 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .ce-f input[type=checkbox],{{WRAPPER}} .ce-f input[type=radio]' => 'accent-color: {{VALUE}}' ] ] );
		$this->add_responsive_control( 'opt_gap', [
			'label'      => 'Space between choices',
			'type'       => Controls_Manager::SLIDER,
			'size_units' => [ 'px', 'em' ],
			'range'      => [ 'px' => [ 'min' => 0, 'max' => 30 ] ],
			'selectors'  => [ '{{WRAPPER}} .ce-f__opts' => 'gap: {{SIZE}}{{UNIT}}' ],
		] );
		$this->add_control( 'opt_inline', [
			'label'        => 'Layout',
			'type'         => Controls_Manager::SWITCHER,
			'label_on'     => 'Row',
			'label_off'    => 'List',
			'return_value' => 'yes',
			'selectors'    => [ '{{WRAPPER}} .ce-f__opts' => 'flex-direction:row;flex-wrap:wrap;column-gap:1.2em' ],
		] );
		$this->end_controls_section();

		/* ================================================================ style: help, errors, headings */
		$this->start_controls_section( 'sec_text', [ 'label' => 'Help, errors and headings', 'tab' => Controls_Manager::TAB_STYLE ] );
		$this->add_control( 'help_color', [ 'label' => 'Help text', 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .ce-f__help' => 'color: {{VALUE}};opacity:1' ] ] );
		$this->add_group_control( Group_Control_Typography::get_type(), [ 'name' => 'help_type', 'selector' => '{{WRAPPER}} .ce-f__help' ] );
		$this->add_control( 'err_color', [
			'label'     => 'Field errors',
			'type'      => Controls_Manager::COLOR,
			'separator' => 'before',
			'selectors' => [ '{{WRAPPER}} .ce-f__err' => 'color: {{VALUE}}', '{{WRAPPER}} .ce-f__field.is-invalid input,{{WRAPPER}} .ce-f__field.is-invalid select,{{WRAPPER}} .ce-f__field.is-invalid textarea' => 'border-color: {{VALUE}}' ],
		] );
		$this->add_control( 'head_color', [ 'label' => 'Headings', 'type' => Controls_Manager::COLOR, 'separator' => 'before', 'selectors' => [ '{{WRAPPER}} .ce-f__heading' => 'color: {{VALUE}}' ] ] );
		$this->add_group_control( Group_Control_Typography::get_type(), [ 'name' => 'head_type', 'selector' => '{{WRAPPER}} .ce-f__heading' ] );
		$this->add_control( 'para_color', [ 'label' => 'Paragraphs', 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .ce-f__text' => 'color: {{VALUE}}' ] ] );
		$this->add_group_control( Group_Control_Typography::get_type(), [ 'name' => 'para_type', 'selector' => '{{WRAPPER}} .ce-f__text' ] );
		$this->end_controls_section();

		/* ================================================================ style: button */
		$this->start_controls_section( 'sec_btn', [ 'label' => 'Button', 'tab' => Controls_Manager::TAB_STYLE ] );
		$this->add_group_control( Group_Control_Typography::get_type(), [ 'name' => 'btn_type', 'selector' => '{{WRAPPER}} .ce-f__btn' ] );
		$this->add_responsive_control( 'btn_align', [
			'label'     => 'Alignment',
			'type'      => Controls_Manager::CHOOSE,
			'options'   => [
				'left'    => [ 'title' => 'Left', 'icon' => 'eicon-text-align-left' ],
				'center'  => [ 'title' => 'Center', 'icon' => 'eicon-text-align-center' ],
				'right'   => [ 'title' => 'Right', 'icon' => 'eicon-text-align-right' ],
				'justify' => [ 'title' => 'Full width', 'icon' => 'eicon-text-align-justify' ],
			],
			'selectors_dictionary' => [
				'left'    => 'display:block;width:auto;margin-left:0;margin-right:auto',
				'center'  => 'display:block;width:auto;margin-left:auto;margin-right:auto',
				'right'   => 'display:block;width:auto;margin-left:auto;margin-right:0',
				'justify' => 'display:block;width:100%',
			],
			'selectors' => [ '{{WRAPPER}} .ce-f__btn' => '{{VALUE}}' ],
		] );
		$this->add_responsive_control( 'btn_pad', [
			'label'      => 'Padding',
			'type'       => Controls_Manager::DIMENSIONS,
			'size_units' => [ 'px', 'em', 'rem' ],
			'selectors'  => [ '{{WRAPPER}} .ce-f__btn' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}}' ],
		] );
		$this->add_responsive_control( 'btn_space', [
			'label'      => 'Space above',
			'type'       => Controls_Manager::SLIDER,
			'size_units' => [ 'px', 'em' ],
			'range'      => [ 'px' => [ 'min' => 0, 'max' => 60 ] ],
			'selectors'  => [ '{{WRAPPER}} .ce-f__btn' => 'margin-top: {{SIZE}}{{UNIT}}' ],
		] );
		$this->add_group_control( Group_Control_Border::get_type(), [ 'name' => 'btn_border', 'selector' => '{{WRAPPER}} .ce-f__btn' ] );
		$this->add_responsive_control( 'btn_radius', [
			'label'      => 'Corner radius',
			'type'       => Controls_Manager::DIMENSIONS,
			'size_units' => [ 'px', '%', 'em' ],
			'selectors'  => [ '{{WRAPPER}} .ce-f .ce-f__btn' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}}' ],
		] );
		$this->start_controls_tabs( 'btn_tabs' );
		$this->start_controls_tab( 'btn_normal', [ 'label' => 'Normal' ] );
		$this->add_control( 'btn_color', [ 'label' => 'Text', 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .ce-f__btn' => 'color: {{VALUE}}' ] ] );
		$this->add_control( 'btn_bg', [ 'label' => 'Background', 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .ce-f__btn' => 'background: {{VALUE}}' ] ] );
		$this->add_group_control( Group_Control_Box_Shadow::get_type(), [ 'name' => 'btn_shadow', 'selector' => '{{WRAPPER}} .ce-f__btn' ] );
		$this->end_controls_tab();
		$this->start_controls_tab( 'btn_hover', [ 'label' => 'Hover' ] );
		$this->add_control( 'btn_hcolor', [ 'label' => 'Text', 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .ce-f__btn:hover,{{WRAPPER}} .ce-f__btn:focus-visible' => 'color: {{VALUE}}' ] ] );
		$this->add_control( 'btn_hbg', [ 'label' => 'Background', 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .ce-f__btn:hover,{{WRAPPER}} .ce-f__btn:focus-visible' => 'background: {{VALUE}};filter:none' ] ] );
		$this->add_control( 'btn_hline', [ 'label' => 'Border', 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .ce-f__btn:hover,{{WRAPPER}} .ce-f__btn:focus-visible' => 'border-color: {{VALUE}}' ] ] );
		$this->add_group_control( Group_Control_Box_Shadow::get_type(), [ 'name' => 'btn_hshadow', 'selector' => '{{WRAPPER}} .ce-f__btn:hover' ] );
		$this->add_control( 'btn_anim', [ 'label' => 'Hover animation', 'type' => Controls_Manager::HOVER_ANIMATION ] );
		$this->end_controls_tab();
		$this->end_controls_tabs();
		$this->end_controls_section();

		/* ================================================================ style: messages */
		$this->start_controls_section( 'sec_msg', [ 'label' => 'Messages', 'tab' => Controls_Manager::TAB_STYLE ] );
		$this->add_control( 'msg_tip', [ 'type' => Controls_Manager::RAW_HTML, 'raw' => 'Tip: turn on Preview a message in the Content tab to see these while you style them.', 'content_classes' => 'elementor-descriptor' ] );
		$this->add_group_control( Group_Control_Typography::get_type(), [ 'name' => 'msg_type', 'selector' => '{{WRAPPER}} .ce-f__msg' ] );
		$this->add_responsive_control( 'msg_radius', [
			'label'      => 'Corner radius',
			'type'       => Controls_Manager::DIMENSIONS,
			'size_units' => [ 'px', 'em' ],
			'selectors'  => [ '{{WRAPPER}} .ce-f__msg' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}}' ],
		] );
		$this->add_control( 'ok_h', [ 'label' => 'Sent', 'type' => Controls_Manager::HEADING, 'separator' => 'before' ] );
		$this->add_control( 'ok_color', [ 'label' => 'Text', 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .ce-f__msg.is-ok' => 'color: {{VALUE}}' ] ] );
		$this->add_control( 'ok_bg', [ 'label' => 'Background', 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .ce-f__msg.is-ok' => 'background: {{VALUE}}' ] ] );
		$this->add_control( 'bad_h', [ 'label' => 'Problem', 'type' => Controls_Manager::HEADING, 'separator' => 'before' ] );
		$this->add_control( 'bad_color', [ 'label' => 'Text', 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .ce-f__msg.is-bad' => 'color: {{VALUE}}' ] ] );
		$this->add_control( 'bad_bg', [ 'label' => 'Background', 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .ce-f__msg.is-bad' => 'background: {{VALUE}}' ] ] );
		$this->end_controls_section();
	}

	private function editing() {
		return class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->editor ) && \Elementor\Plugin::$instance->editor->is_edit_mode();
	}

	protected function render() {
		$s  = $this->get_settings_for_display();
		$id = (int) ( $s['form_id'] ?? 0 );
		if ( ! $id ) {
			if ( $this->editing() ) {
				echo '<div class="ce-f-el-empty" style="padding:28px;border:1px dashed rgba(128,128,128,.5);border-radius:10px;text-align:center;font:14px/1.5 system-ui,sans-serif;opacity:.8">Choose a form in the widget’s Content tab.</div>';
			}
			return;
		}
		$html = CE_Forms::shortcode( [ 'id' => $id, 'theme' => (string) ( $s['theme'] ?? '' ), 'submit' => (string) ( $s['button_text'] ?? '' ) ] );
		if ( ! empty( $s['btn_anim'] ) ) {
			$html = str_replace( 'class="ce-f__btn"', 'class="ce-f__btn elementor-animation-' . esc_attr( $s['btn_anim'] ) . '"', $html );
		}
		if ( $this->editing() && in_array( $s['preview_msg'] ?? '', [ 'ok', 'bad' ], true ) ) {
			$form = CE_Forms::get( $id );
			$text = 'ok' === $s['preview_msg'] ? (string) ( $form->config['settings']['success'] ?? 'Thanks, your message has been sent.' ) : 'Please fix the highlighted fields.';
			$html = str_replace( '<div class="ce-f__msg" role="status" aria-live="polite"></div>', '<div class="ce-f__msg is-' . $s['preview_msg'] . '" role="status" aria-live="polite">' . esc_html( $text ) . '</div>', $html );
		}
		echo $html; // phpcs:ignore -- built and escaped by CE_Forms::shortcode()
	}
}

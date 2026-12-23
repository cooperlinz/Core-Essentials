<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Loaded only once PHPMailer is (CE_Mailer::install). WordPress 6.8+ has WP_PHPMailer, which translates errors.

trait CE_PHPMailer_API {
	/** The "ceapi" transport: PHPMailer calls this from postSend() when $Mailer is "ceapi". */
	public function ceapiSend( $header, $body ) {
		return CE_Mailer::send( $this, $header, $body );
	}
}

if ( class_exists( 'WP_PHPMailer' ) ) {
	class CE_PHPMailer extends WP_PHPMailer { // phpcs:ignore
		use CE_PHPMailer_API;
	}
} else {
	class CE_PHPMailer extends PHPMailer\PHPMailer\PHPMailer { // phpcs:ignore
		use CE_PHPMailer_API;
	}
}

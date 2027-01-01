<?php
defined( 'ABSPATH' ) || exit;

/**
 * "Chrome 140 · Windows" from the User-Agent header, stored with feedback so
 * editors can reproduce what a reviewer saw. Only this summary is kept.
 */
class Erdo_Draft_Links_Client_Info {

	public static function summary(): string {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( '' === $ua ) {
			return '';
		}

		// Order matters: most browsers also claim to be Chrome and Safari.
		$browser = '';
		foreach ( array(
			'Edge'             => '/Edg(?:e|A|iOS)?\/(\d+)/',
			'Samsung Internet' => '/SamsungBrowser\/(\d+)/',
			'Opera'            => '/(?:OPR|Opera)\/(\d+)/',
			'Firefox'          => '/(?:Firefox|FxiOS)\/(\d+)/',
			'Chrome'           => '/(?:Chrome|CriOS)\/(\d+)/',
			'Safari'           => '/Version\/(\d+)[\d.]* (?:Mobile\/\S+ )?Safari/',
		) as $name => $pattern ) {
			if ( preg_match( $pattern, $ua, $match ) ) {
				$browser = $name . ' ' . $match[1];
				break;
			}
		}

		$system = '';
		foreach ( array(
			'iPhone'    => '/iPhone/',
			'iPad'      => '/iPad/',
			'Android'   => '/Android/',
			'Windows'   => '/Windows/',
			'macOS'     => '/Mac OS X|Macintosh/',
			'ChromeOS'  => '/CrOS/',
			'Linux'     => '/Linux/',
		) as $name => $pattern ) {
			if ( preg_match( $pattern, $ua ) ) {
				$system = $name;
				break;
			}
		}

		return implode( ' · ', array_filter( array( $browser, $system ) ) );
	}
}

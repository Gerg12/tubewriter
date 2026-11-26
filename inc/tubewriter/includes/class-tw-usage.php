<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Daily Gemini + YouTube usage counters (Pacific calendar day, same as YouTube reset).
 * Global project totals are for site admins only.
 */
class TW_Usage {

	const OPTION_GEMINI  = 'tw_gemini_usage';
	const OPTION_SEARCH  = 'tw_search_usage';
	const YT_DAILY_LIMIT = 10000;
	const WARN_RATIO     = 0.8;

	/** Pacific Y-m-d. */
	public static function day() {
		return ( new DateTime( 'now', new DateTimeZone( 'America/Los_Angeles' ) ) )->format( 'Y-m-d' );
	}

	/** @return int Gemini generateContent requests today (project-wide). */
	public static function gemini_today() {
		$row = get_option( self::OPTION_GEMINI, array() );
		if ( ! is_array( $row ) || ( $row['day'] ?? '' ) !== self::day() ) {
			return 0;
		}
		return (int) ( $row['count'] ?? 0 );
	}

	/** Count one Gemini HTTP request against today's project total. */
	public static function record_gemini() {
		$day = self::day();
		$row = get_option( self::OPTION_GEMINI, array() );
		$n   = ( is_array( $row ) && ( $row['day'] ?? '' ) === $day ) ? (int) ( $row['count'] ?? 0 ) : 0;
		update_option( self::OPTION_GEMINI, array( 'day' => $day, 'count' => $n + 1 ), false );
	}

	/** search.list calls today (separate Google bucket, max 100). */
	public static function search_today() {
		$row = get_option( self::OPTION_SEARCH, array() );
		if ( ! is_array( $row ) || ( $row['day'] ?? '' ) !== self::day() ) {
			return 0;
		}
		return (int) ( $row['count'] ?? 0 );
	}

	public static function record_search() {
		$day = self::day();
		$row = get_option( self::OPTION_SEARCH, array() );
		$n   = ( is_array( $row ) && ( $row['day'] ?? '' ) === $day ) ? (int) ( $row['count'] ?? 0 ) : 0;
		update_option( self::OPTION_SEARCH, array( 'day' => $day, 'count' => $n + 1 ), false );
	}

	/** YouTube units from the shared project counter. */
	public static function youtube_today() {
		return class_exists( 'TW_YouTube' ) ? (int) TW_YouTube::quota_used() : 0;
	}

	/** True when current user may see project-wide quota. */
	public static function can_view_global() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Admin-only snapshot for UI / AJAX.
	 *
	 * @return array{gemini:int,youtube:int,youtube_limit:int,search:int,warn:bool}|array{}
	 */
	public static function snapshot_for_admin() {
		if ( ! self::can_view_global() ) {
			return array();
		}
		$yt = self::youtube_today();
		return array(
			'gemini'         => self::gemini_today(),
			'youtube'        => $yt,
			'youtube_limit'  => self::YT_DAILY_LIMIT,
			'search'         => self::search_today(),
			'warn'           => $yt >= (int) floor( self::YT_DAILY_LIMIT * self::WARN_RATIO ),
		);
	}

	/** One-line admin readout. Empty string for non-admins. */
	public static function admin_line_html() {
		if ( ! self::can_view_global() ) {
			return '';
		}
		$s = self::snapshot_for_admin();
		$line = sprintf(
			'Gemini: %s requests today / YouTube: %s of %s units',
			number_format_i18n( (int) $s['gemini'] ),
			number_format_i18n( (int) $s['youtube'] ),
			number_format_i18n( (int) $s['youtube_limit'] )
		);
		if ( ! empty( $s['warn'] ) ) {
			$line .= ' — YouTube usage past 80%. Prefer local index and avoid caption pulls.';
		}
		return $line;
	}

	/**
	 * Email site admin about a Gemini 429. At most once per hour.
	 *
	 * @param string $detail Error detail / which limit if known.
	 */
	public static function maybe_mail_gemini_429( $detail ) {
		if ( get_transient( 'tw_gemini_429_mail' ) ) {
			return;
		}
		set_transient( 'tw_gemini_429_mail', 1, HOUR_IN_SECONDS );
		$to = get_option( 'admin_email' );
		if ( ! is_email( $to ) ) {
			return;
		}
		$subject = '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] Gemini rate limit hit';
		$body    = "UploadWriter hit a Gemini 429 (RESOURCE_EXHAUSTED).\n\n"
			. 'Detail: ' . wp_strip_all_tags( (string) $detail ) . "\n"
			. 'Gemini requests today: ' . self::gemini_today() . "\n"
			. 'Time (Pacific day): ' . self::day() . "\n\n"
			. "This email is throttled to once per hour.\n";
		wp_mail( $to, $subject, $body );
	}

	/**
	 * Admin notice when YouTube project usage crosses 80%.
	 */
	public static function maybe_admin_quota_notice() {
		if ( ! is_admin() || ! self::can_view_global() ) {
			return;
		}
		$s = self::snapshot_for_admin();
		if ( empty( $s['warn'] ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>UploadWriter:</strong> '
			. esc_html( self::admin_line_html() )
			. '</p></div>';
	}
}

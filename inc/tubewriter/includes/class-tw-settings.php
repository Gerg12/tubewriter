<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Option storage. Everything lives in wp_options on the user's own local site.
 * Front-end accounts store identity and prompts in user meta via TW_Store.
 */
class TW_Settings {

	const KEYS = array(
		'client_id',
		'client_secret',
		'gemini_key',
		'openai_key',
		'openai_model',
		'model',
		'text_provider',
		'image_provider',
		'image_model',
		'openai_image_model',
		'openai_image_quality',
		'thumb_enhance_intensity',
		'prompt',
		'thumb_prompt',
		'thumb_render_prompt',
		'thumb_ai_for_users',
		'beta_access',
		'timezone',
		'default_time',
		'default_language',
		'default_category',
		'channel_name',
		'channel_short',
		'creator_name',
		'brand_tag',
		'brand_hashtag',
		'warning_title',
		'warning_close',
		'chapters_heading',
		'channel_logo_brief',
		'identity_complete',
	);

	/** Keys that resolve user own → admin-assigned → site option when in user context. */
	const USER_SITE_FALLBACK = array(
		'gemini_key',
		'openai_key',
		'model',
		'openai_model',
		'text_provider',
		'image_provider',
		'image_model',
		'openai_image_model',
		'openai_image_quality',
	);

	/** Text AI picker (Generate / revise). */
	const TEXT_PROVIDERS = array(
		'openai' => 'ChatGPT',
		'gemini' => 'Gemini',
	);

	/** Gemini text models for Settings / profile / Account dropdowns. */
	const GEMINI_MODELS = array(
		'gemini-3.5-flash-lite' => 'Gemini 3.5 Flash Lite (recommended, free-tier friendly)',
		'gemini-3.6-flash'      => 'Gemini 3.6 Flash',
		'gemini-3.8-flash'      => 'Gemini 3.8 Flash (tight free-tier limits)',
		'gemini-2.5-flash'      => 'Gemini 2.5 Flash',
		'gemini-flash-latest'   => 'Gemini Flash (latest alias)',
	);

	/** OpenAI / ChatGPT text models for Settings / profile / Account dropdowns. */
	const OPENAI_MODELS = array(
		'gpt-4.1'      => 'GPT-4.1 (recommended)',
		'gpt-4.1-mini' => 'GPT-4.1 Mini',
		'gpt-4o'       => 'GPT-4o',
		'gpt-4o-mini'  => 'GPT-4o Mini',
		'o4-mini'      => 'o4-mini',
		'o3'           => 'o3',
	);

	/**
	 * Print <option> list for a text-model family.
	 *
	 * @param string $family  gemini|openai
	 * @param string $selected Current value.
	 * @param string $empty_label When non-empty, first option value="" with this label.
	 */
	public static function render_model_options( $family, $selected, $empty_label = '' ) {
		$choices  = ( 'openai' === $family ) ? self::OPENAI_MODELS : self::GEMINI_MODELS;
		$selected = (string) $selected;
		if ( '' !== $empty_label ) {
			printf(
				'<option value="" %s>%s</option>',
				selected( $selected, '', false ),
				esc_html( $empty_label )
			);
		}
		if ( '' !== $selected && ! isset( $choices[ $selected ] ) ) {
			printf(
				'<option value="%s" selected>%s</option>',
				esc_attr( $selected ),
				esc_html( $selected . ' (current)' )
			);
		}
		foreach ( $choices as $id => $label ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $id ),
				selected( $selected, $id, false ),
				esc_html( $label )
			);
		}
	}

	/**
	 * Sanitize a posted model id against the known list (keeps unknown current values).
	 *
	 * @param string $family gemini|openai
	 * @param string $value
	 * @param bool   $allow_empty
	 * @return string
	 */
	public static function sanitize_model( $family, $value, $allow_empty = false ) {
		$value    = sanitize_text_field( (string) $value );
		$choices  = ( 'openai' === $family ) ? self::OPENAI_MODELS : self::GEMINI_MODELS;
		$fallback = ( 'openai' === $family ) ? TW_DEFAULT_OPENAI_MODEL : TW_DEFAULT_MODEL;
		if ( '' === $value ) {
			return $allow_empty ? '' : $fallback;
		}
		if ( isset( $choices[ $value ] ) ) {
			return $value;
		}
		// Allow a previously saved custom id through once so a save does not wipe it.
		return $value;
	}

	/**
	 * Friendly label for the site-level model (for “Site default (…)” options).
	 *
	 * @param string $family gemini|openai
	 * @return string
	 */
	public static function get_site_model_label( $family ) {
		$key     = ( 'openai' === $family ) ? 'openai_model' : 'model';
		$choices = ( 'openai' === $family ) ? self::OPENAI_MODELS : self::GEMINI_MODELS;
		$id      = (string) TW_Store::get_site( $key, '' );
		if ( '' === $id ) {
			$id = ( 'openai' === $family ) ? TW_DEFAULT_OPENAI_MODEL : TW_DEFAULT_MODEL;
		}
		return isset( $choices[ $id ] ) ? $choices[ $id ] : $id;
	}

	const DEFAULTS = array(
		'default_time'              => '07:30',
		'default_language'          => 'en',
		'default_category'          => '20',
		'openai_image_quality'      => 'high',
		'thumb_enhance_intensity'   => '4',
		'thumb_ai_for_users'        => '',
		'beta_access'               => '',
	);

	/** Cinematic gameplay polish intensity for AI thumbnail generation (1–5). */
	const THUMB_ENHANCE_LEVELS = array(
		'1' => '1 — Natural',
		'2' => '2 — Enhanced',
		'3' => '3 — Cinematic',
		'4' => '4 — AAA Promotional (default)',
		'5' => '5 — Maximum Thumbnail Punch',
	);

	/** Example values shown in onboarding (Gregatron). Not auto-saved for new users. */
	const IDENTITY_EXAMPLES = array(
		'channel_name'       => 'Gregatron Games',
		'channel_short'      => 'GG',
		'creator_name'       => 'Greg',
		'brand_tag'          => 'Gregatron Games',
		'brand_hashtag'      => '#GregatronGames',
		'warning_title'      => 'THE GG ALGORITHM WARNING',
		'warning_close'      => 'The slop will continue until morale improves.',
		'chapters_heading'   => '🛑 THE CERTIFIED CHRONO SLOP BREAKDOWN 🛑',
		'channel_logo_brief' => 'Stacked mark: large orange GG with a heavy black outline, and GREGATRON GAMES in smaller white block letters underneath.',
	);

	const IDENTITY_REQUIRED = array(
		'channel_name',
		'creator_name',
		'brand_hashtag',
		'warning_title',
		'warning_close',
		'chapters_heading',
		'channel_logo_brief',
	);

	const IDENTITY_KEYS = array(
		'channel_name',
		'channel_short',
		'creator_name',
		'brand_tag',
		'brand_hashtag',
		'warning_title',
		'warning_close',
		'chapters_heading',
		'channel_logo_brief',
	);

	const IMAGE_PROVIDERS = array(
		'openai' => 'OpenAI (ChatGPT image)',
		'gemini' => 'Gemini',
	);

	const OPENAI_QUALITIES = array(
		'low'    => 'Instant',
		'medium' => 'Medium',
		'high'   => 'High',
		'auto'   => 'Auto',
	);

	/** Video language choices (YouTube language codes). */
	const LANGUAGES = array(
		'en'    => 'English',
		'en-US' => 'English (United States)',
		'en-GB' => 'English (United Kingdom)',
		'es'    => 'Spanish',
		'fr'    => 'French',
		'de'    => 'German',
		'pt-BR' => 'Portuguese (Brazil)',
		'ja'    => 'Japanese',
		'ko'    => 'Korean',
	);

	/** Common YouTube category ids (US region). */
	const CATEGORIES = array(
		'20' => 'Gaming',
		'24' => 'Entertainment',
		'23' => 'Comedy',
		'22' => 'People & Blogs',
		'28' => 'Science & Technology',
		'27' => 'Education',
	);

	const CRON_CLEANUP_THUMBS = 'tw_cleanup_generated_thumbs';
	const CRON_CLEANUP_YT     = 'tw_cleanup_disconnected_youtube';

	public static function activate() {
		if ( false === get_option( 'tw_prompt', false ) ) {
			add_option( 'tw_prompt', self::default_prompt(), '', false );
		}
		if ( false === get_option( 'tw_thumb_prompt', false ) ) {
			add_option( 'tw_thumb_prompt', self::default_thumb_prompt(), '', false );
		}
		if ( false === get_option( 'tw_thumb_render_prompt', false ) ) {
			add_option( 'tw_thumb_render_prompt', self::default_thumb_render_prompt(), '', false );
		}
		if ( false === get_option( 'tw_model', false ) ) {
			add_option( 'tw_model', TW_DEFAULT_MODEL, '', false );
		}
		if ( false === get_option( 'tw_image_model', false ) ) {
			add_option( 'tw_image_model', TW_DEFAULT_IMAGE_MODEL, '', false );
		}
		if ( false === get_option( 'tw_openai_image_model', false ) ) {
			add_option( 'tw_openai_image_model', TW_DEFAULT_OPENAI_IMAGE_MODEL, '', false );
		}
		if ( false === get_option( 'tw_openai_model', false ) ) {
			add_option( 'tw_openai_model', TW_DEFAULT_OPENAI_MODEL, '', false );
		}
		if ( false === get_option( 'tw_image_provider', false ) ) {
			add_option( 'tw_image_provider', TW_DEFAULT_IMAGE_PROVIDER, '', false );
		}
		self::schedule_thumb_cleanup();
		self::schedule_youtube_cache_cleanup();
	}

	/** Schedule daily orphan generated-thumbnail cleanup. */
	public static function schedule_thumb_cleanup() {
		if ( ! wp_next_scheduled( self::CRON_CLEANUP_THUMBS ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_CLEANUP_THUMBS );
		}
	}

	/** Schedule daily purge of YouTube API cache for long-disconnected accounts. */
	public static function schedule_youtube_cache_cleanup() {
		if ( ! wp_next_scheduled( self::CRON_CLEANUP_YT ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_CLEANUP_YT );
		}
	}

	/** Clear scheduled cleanup on deactivate. */
	public static function deactivate() {
		foreach ( array( self::CRON_CLEANUP_THUMBS, self::CRON_CLEANUP_YT ) as $hook ) {
			$ts = wp_next_scheduled( $hook );
			while ( $ts ) {
				wp_unschedule_event( $ts, $hook );
				$ts = wp_next_scheduled( $hook );
			}
		}
	}

	public static function default_prompt() {
		return include TW_DIR . 'includes/default-prompt.php';
	}

	/**
	 * The saved prompt overrides the file. If it still has the old short-description
	 * cap, replace it with the current default so Generate writes the full 5,000-character package.
	 */
	public static function maybe_upgrade_prompt() {
		$saved = get_option( 'tw_prompt', false );
		if ( ! is_string( $saved ) || '' === trim( $saved ) ) {
			return;
		}
		if ( false === strpos( $saved, 'under 1,500 characters' ) && false === strpos( $saved, 'under 1,200 characters' ) ) {
			return;
		}
		update_option( 'tw_prompt', self::default_prompt(), false );
	}

	/**
	 * Prefer Gemini 3.5 Flash Lite (higher free-tier RPM/RPD). Moves empty or prior
	 * site default (3.6-flash) once. Leaves an explicit 3.8 / 2.5 choice alone.
	 */
	public static function maybe_upgrade_gemini_model() {
		if ( get_option( 'tw_gemini_model_v5', false ) ) {
			return;
		}
		$current = strtolower( trim( (string) get_option( 'tw_model', '' ) ) );
		if ( '' === $current || 'gemini-3.6-flash' === $current ) {
			update_option( 'tw_model', TW_DEFAULT_MODEL, false );
		}
		update_option( 'tw_gemini_model_v5', 1, false );
		update_option( 'tw_gemini_model_v4', 1, false );
	}

	/**
	 * True when a stored brief prompt is an older stock template that should be replaced.
	 *
	 * @param string $brief
	 * @return bool
	 */
	public static function thumb_brief_needs_upgrade( $brief ) {
		if ( ! is_string( $brief ) || '' === trim( $brief ) ) {
			return false;
		}
		return (
			false !== strpos( $brief, 'Prefer none if the image already sells the moment' )
			|| false !== strpos( $brief, 'A plain gameplay still, a cinematic painting' )
			|| false !== strpos( $brief, 'The plugin adds the avatar, the GG logo, the bottom-right game logo' )
			|| false !== strpos( $brief, 'Lower left: the bald brown commander already in the screenshot' )
			|| false !== strpos( $brief, 'anime commander in the olive uniform with the cat' )
			|| false !== strpos( $brief, 'Do not invent a different person. Do not default to a generic bald commander' )
			|| false !== strpos( $brief, 'safe zone at least 140px from every edge' )
			|| false !== strpos( $brief, 'safe zone at least 160px from every edge' )
			|| false !== strpos( $brief, 'A picture-in-picture inset only when a second screenshot shows a different moment' )
			|| false !== strpos( $brief, 'The target layout is a polished gameplay card, not a poster' )
			|| false !== strpos( $brief, 'The target layout is a polished ChatGPT-style gameplay card' )
			|| false !== strpos( $brief, 'Headline, logos, and any inset stay at least 100px from every edge' )
			|| (
				false !== strpos( $brief, 'You look at up to two gameplay screenshots plus the draft title, description and transcript.' )
				&& false === strpos( $brief, 'channel logo only, UNLESS' )
			)
			|| (
				false !== strpos( $brief, 'Describe only what the screenshots show.' )
				&& false === strpos( $brief, 'Prefer attached screenshots when present' )
			)
			|| (
				false !== strpos( $brief, 'Exact 16:9. Image 1 full-bleed to the rim when attached.' )
				&& false === strpos( $brief, 'SAFE ZONE' )
			)
			|| (
				false !== strpos( $brief, 'Target: a polished ChatGPT-style gameplay card' )
				&& false === strpos( $brief, 'enhanced gameplay screenshot card' )
				&& false === strpos( $brief, 'AAA promotional artwork' )
			)
			|| (
				false !== strpos( $brief, 'SAFE ZONE: headline, logos, and any inset stay at least 150px' )
				&& false === strpos( $brief, 'Preserve every character in Image 1' )
			)
			|| (
				false !== strpos( $brief, 'skilled designer would grade in Photoshop' )
				&& false === strpos( $brief, 'AAA promotional artwork' )
			)
			|| (
				false !== strpos( $brief, 'the polished thumbnail IS that shot, graded' )
				&& false === strpos( $brief, 'cinematically enhanced' )
			)
			|| (
				false !== strpos( $brief, 'AAA promotional artwork' )
				&& false !== strpos( $brief, 'SAFE ZONE' )
				&& false === strpos( $brief, 'FOREGROUND OVERLAP' )
			)
		);
	}

	/**
	 * True when a stored render prompt is an older stock template that should be replaced.
	 *
	 * @param string $render
	 * @return bool
	 */
	public static function thumb_render_needs_upgrade( $render ) {
		if ( ! is_string( $render ) || '' === trim( $render ) ) {
			return false;
		}
		return (
			false !== strpos( $render, 'No fake borders, no watermark, no channel logo' )
			|| false !== strpos( $render, 'If the brief says no inset' )
			|| false !== strpos( $render, 'This corner is the inset, never the game logo' )
			|| false !== strpos( $render, 'Never square. Never portrait. Never 3:2.' )
			|| false !== strpos( $render, 'The working canvas is taller than 16:9' )
			|| false !== strpos( $render, 'The recurring avatar is a bald brown-skinned man' )
			|| false !== strpos( $render, 'Leave at least 100px of image to the left of the text' )
			|| false !== strpos( $render, 'Do not swap in a generic bald commander when the screenshot already has someone else' )
			|| false !== strpos( $render, 'Military stencil, chipped, not a thin font' )
			|| false !== strpos( $render, 'at least 140px inward from every edge' )
			|| false !== strpos( $render, 'Prefer 180px from the top and bottom' )
			|| false !== strpos( $render, 'at least 160px inward from every edge' )
			|| false !== strpos( $render, 'Edge padding is the top priority after the gameplay shot' )
			|| false !== strpos( $render, 'Add a picture-in-picture card only when the brief describes one' )
			|| false !== strpos( $render, 'thin dark border, sits fully inside the central 84 percent' )
			|| false !== strpos( $render, 'thin light border and a soft drop shadow' )
			|| false !== strpos( $render, 'about 8 percent empty gameplay between each graphic and the frame' )
			|| false !== strpos( $render, 'Controlled cinematic S-curve, selective clarity on the hero subject' )
			|| false !== strpos( $render, 'REAL GAMEPLAY + cinematic polish + clear story + bold typography' )
			|| (
				false !== strpos( $render, 'You polish one {{channel_name}} YouTube thumbnail from the supplied gameplay screenshot. The screenshot stays the foundation. Do not replace it with a new illustration.' )
				&& false === strpos( $render, 'When no screenshot is attached' )
			)
			|| false !== strpos( $render, 'WHEN SCREENSHOTS ARE ATTACHED (ENHANCE ONLY)' )
			|| false !== strpos( $render, 'Controlled cinematic S-curve' )
			|| false !== strpos( $render, 'Corner logos are pasted later by the app. Do not paint channel or game logos.' )
			|| false !== strpos( $render, 'Every overlay sits at least 120px in from the edges' )
			|| (
				false === strpos( $render, 'LOGOS (normal case — no logo PNG attached)' )
				&& false === strpos( $render, 'CINEMATIC ENHANCEMENT PIPELINE' )
				&& (
					false !== strpos( $render, 'LAYERS (this is the whole job)' )
					|| false !== strpos( $render, 'TARGET LOOK' )
					|| false !== strpos( $render, 'LOWER-LEFT BRANDING' )
					|| false !== strpos( $render, 'You are the thumbnail art director' )
				)
			)
			|| (
				false !== strpos( $render, 'You are the thumbnail art director' )
				&& false === strpos( $render, 'SAFE ZONE' )
			)
			|| (
				false !== strpos( $render, 'LAYERS (this is the whole job)' )
				&& false === strpos( $render, 'CHARACTERS FROM THE SCREENSHOT' )
			)
			|| (
				false !== strpos( $render, 'PRIMARY RULE' )
				&& false === strpos( $render, 'Photoshop' )
			)
			|| (
				false !== strpos( $render, 'Line 1: largest; white fill, thick black outline, colored outer stroke, strong shadow.' )
				&& false === strpos( $render, 'Follow the brief\'s Headline Typography exactly' )
			)
			|| (
				(
					false !== strpos( $render, 'BACKGROUND POLISH (allowed)' )
					|| false !== strpos( $render, 'mild depth only' )
					|| false !== strpos( $render, 'Feel like a skilled human designer graded' )
					|| false !== strpos( $render, 'slight saturation, subject separation' )
				)
				&& false === strpos( $render, 'CINEMATIC ENHANCEMENT PIPELINE' )
			)
			|| (
				false !== strpos( $render, 'CINEMATIC ENHANCEMENT PIPELINE' )
				&& false === strpos( $render, 'FOREGROUND OVERLAP' )
			)
		);
	}

	/**
	 * Replace older stock thumbnail prompts with the packaged cinematic template.
	 * Upgrades site options and, when a front-end user context is active, that user's copy.
	 * Leave a prompt alone once it has been edited away from those stock lines.
	 */
	public static function maybe_upgrade_thumb_prompts() {
		$brief = get_option( 'tw_thumb_prompt', false );
		if ( self::thumb_brief_needs_upgrade( $brief ) ) {
			update_option( 'tw_thumb_prompt', self::default_thumb_prompt(), false );
		}
		$render = get_option( 'tw_thumb_render_prompt', false );
		if ( self::thumb_render_needs_upgrade( $render ) ) {
			update_option( 'tw_thumb_render_prompt', self::default_thumb_render_prompt(), false );
		}
		if ( TW_Context::is_user() ) {
			$user_brief = TW_Store::get( 'thumb_prompt', '' );
			if ( self::thumb_brief_needs_upgrade( $user_brief ) ) {
				TW_Store::set( 'thumb_prompt', self::default_thumb_prompt() );
			}
			$user_render = TW_Store::get( 'thumb_render_prompt', '' );
			if ( self::thumb_render_needs_upgrade( $user_render ) ) {
				TW_Store::set( 'thumb_render_prompt', self::default_thumb_render_prompt() );
			}
		}
	}

	/**
	 * Move sites off deprecated chatgpt-image-latest (3:2 only) onto a true 16:9 model.
	 * Runs once. Leaves a custom non-default model alone.
	 */
	public static function maybe_upgrade_openai_image_model() {
		if ( get_option( 'tw_openai_image_model_v2', false ) ) {
			return;
		}
		$current = strtolower( trim( (string) get_option( 'tw_openai_image_model', '' ) ) );
		$legacy  = (
			'' === $current
			|| 'chatgpt-image-latest' === $current
			|| 'gpt-image-1' === $current
			|| 'gpt-image-1.5' === $current
		);
		if ( $legacy ) {
			update_option( 'tw_openai_image_model', TW_DEFAULT_OPENAI_IMAGE_MODEL, false );
		}
		update_option( 'tw_openai_image_model_v2', 1, false );
	}

	public static function default_thumb_prompt() {
		return include TW_DIR . 'includes/default-thumb-prompt.php';
	}

	public static function default_thumb_render_prompt() {
		return include TW_DIR . 'includes/default-thumb-render-prompt.php';
	}

	/** Saved identity map (empty strings until the user finishes onboarding). */
	public static function identity() {
		$out = array();
		foreach ( self::IDENTITY_KEYS as $key ) {
			$out[ $key ] = self::normalize_identity_value( $key, (string) TW_Store::get( $key, '' ) );
		}
		if ( '' === $out['channel_short'] && '' !== $out['channel_name'] ) {
			$out['channel_short'] = self::guess_short( $out['channel_name'] );
		}
		if ( '' === $out['brand_tag'] && '' !== $out['channel_name'] ) {
			$out['brand_tag'] = $out['channel_name'];
		}
		return $out;
	}

	/** True when required identity fields were saved. */
	public static function identity_complete() {
		if ( '1' === (string) TW_Store::get( 'identity_complete', '' ) ) {
			return true;
		}
		// Treat a fully filled identity as complete even if the flag was never set.
		$id = self::identity();
		foreach ( self::IDENTITY_REQUIRED as $key ) {
			if ( '' === trim( (string) ( $id[ $key ] ?? '' ) ) ) {
				return false;
			}
		}
		return true;
	}

	/** Example hint for a field (Gregatron sample for onboarding UI). */
	public static function identity_example( $key ) {
		return (string) ( self::IDENTITY_EXAMPLES[ $key ] ?? '' );
	}

	/**
	 * Replace {{channel_name}} style tokens with the saved identity.
	 *
	 * @param string $text
	 * @return string
	 */
	public static function expand_prompt( $text ) {
		$text = (string) $text;
		$id   = self::identity();
		$map  = array(
			'{{channel_name}}'       => $id['channel_name'],
			'{{channel_short}}'      => $id['channel_short'],
			'{{creator_name}}'       => $id['creator_name'],
			'{{brand_tag}}'          => $id['brand_tag'],
			'{{brand_hashtag}}'      => $id['brand_hashtag'],
			'{{warning_title}}'      => $id['warning_title'],
			'{{warning_close}}'      => $id['warning_close'],
			'{{chapters_heading}}'   => $id['chapters_heading'],
			'{{channel_logo_brief}}' => $id['channel_logo_brief'],
		);
		return strtr( $text, $map );
	}

	/** Voice / thumb prompt with identity tokens expanded for the model. */
	public static function prompt_for_ai( $key ) {
		return self::expand_prompt( self::get( $key ) );
	}

	/**
	 * Save identity (+ optional prompts) from a POST array.
	 * Returns true when required fields are present and identity_complete is set.
	 *
	 * @param array $post
	 * @param bool  $include_prompts Also save the three prompt textareas when present.
	 * @return bool
	 */
	public static function save_identity_from_post( array $post, $include_prompts = true ) {
		$channel_name = sanitize_text_field( wp_unslash( $post['tw_channel_name'] ?? '' ) );
		$channel_short = sanitize_text_field( wp_unslash( $post['tw_channel_short'] ?? '' ) );
		$creator_name = sanitize_text_field( wp_unslash( $post['tw_creator_name'] ?? '' ) );
		$brand_tag = sanitize_text_field( wp_unslash( $post['tw_brand_tag'] ?? '' ) );
		$brand_hashtag = sanitize_text_field( wp_unslash( $post['tw_brand_hashtag'] ?? '' ) );
		$warning_title = sanitize_text_field( wp_unslash( $post['tw_warning_title'] ?? '' ) );
		$warning_close = sanitize_text_field( wp_unslash( $post['tw_warning_close'] ?? '' ) );
		$chapters_heading = wp_check_invalid_utf8( (string) wp_unslash( $post['tw_chapters_heading'] ?? '' ) );
		$chapters_heading = sanitize_text_field( $chapters_heading );
		$logo_brief = wp_check_invalid_utf8( (string) wp_unslash( $post['tw_channel_logo_brief'] ?? '' ) );
		$logo_brief = sanitize_textarea_field( $logo_brief );

		if ( '' !== $brand_hashtag && '#' !== substr( $brand_hashtag, 0, 1 ) ) {
			$brand_hashtag = '#' . ltrim( $brand_hashtag, '#' );
		}
		if ( '' === $channel_short && '' !== $channel_name ) {
			$channel_short = self::guess_short( $channel_name );
		}
		if ( '' === $brand_tag && '' !== $channel_name ) {
			$brand_tag = $channel_name;
		}

		self::set( 'channel_name', $channel_name );
		self::set( 'channel_short', $channel_short );
		self::set( 'creator_name', $creator_name );
		self::set( 'brand_tag', $brand_tag );
		self::set( 'brand_hashtag', $brand_hashtag );
		self::set( 'warning_title', $warning_title );
		self::set( 'warning_close', $warning_close );
		self::set( 'chapters_heading', $chapters_heading );
		self::set( 'channel_logo_brief', $logo_brief );

		if ( $include_prompts ) {
			if ( array_key_exists( 'tw_prompt', $post ) ) {
				$prompt = wp_check_invalid_utf8( (string) wp_unslash( $post['tw_prompt'] ) );
				self::set( 'prompt', $prompt );
			}
			if ( array_key_exists( 'tw_thumb_prompt', $post ) ) {
				$thumb = wp_check_invalid_utf8( (string) wp_unslash( $post['tw_thumb_prompt'] ) );
				self::set( 'thumb_prompt', $thumb );
			}
			if ( array_key_exists( 'tw_thumb_render_prompt', $post ) ) {
				$render = wp_check_invalid_utf8( (string) wp_unslash( $post['tw_thumb_render_prompt'] ) );
				self::set( 'thumb_render_prompt', $render );
			}
		}

		$complete = '' !== $channel_name
			&& '' !== $creator_name
			&& '' !== $brand_hashtag
			&& '' !== $warning_title
			&& '' !== $warning_close
			&& '' !== $chapters_heading
			&& '' !== $logo_brief;

		self::set( 'identity_complete', $complete ? '1' : '' );
		return $complete;
	}

	private static function guess_short( $channel_name ) {
		$words = preg_split( '/\s+/', trim( (string) $channel_name ) );
		if ( ! $words ) {
			return '';
		}
		if ( count( $words ) === 1 ) {
			return strtoupper( substr( $words[0], 0, 2 ) );
		}
		$short = '';
		foreach ( array_slice( $words, 0, 3 ) as $word ) {
			$short .= strtoupper( substr( $word, 0, 1 ) );
		}
		return $short;
	}

	private static function normalize_identity_value( $key, $value ) {
		$value = (string) $value;
		if ( 'chapters_heading' === $key ) {
			// utf8 (not utf8mb4) stores the stop-sign emoji as ?.
			$value = str_replace(
				'? THE CERTIFIED CHRONO SLOP BREAKDOWN ?',
				'🛑 THE CERTIFIED CHRONO SLOP BREAKDOWN 🛑',
				$value
			);
		}
		return $value;
	}

	/**
	 * Google OAuth Web client ID. Prefer wp-config constant; fall back to Settings.
	 * Define UPLOADWRITER_GOOGLE_CLIENT_ID in wp-config.php (do not commit the value).
	 */
	public static function google_client_id() {
		if ( defined( 'UPLOADWRITER_GOOGLE_CLIENT_ID' ) && is_string( UPLOADWRITER_GOOGLE_CLIENT_ID ) && '' !== UPLOADWRITER_GOOGLE_CLIENT_ID ) {
			return UPLOADWRITER_GOOGLE_CLIENT_ID;
		}
		return (string) TW_Store::get( 'client_id', '' );
	}

	/**
	 * Google OAuth Web client secret. Prefer wp-config constant; fall back to Settings.
	 * Define UPLOADWRITER_GOOGLE_CLIENT_SECRET in wp-config.php (do not commit the value).
	 */
	public static function google_client_secret() {
		if ( defined( 'UPLOADWRITER_GOOGLE_CLIENT_SECRET' ) && is_string( UPLOADWRITER_GOOGLE_CLIENT_SECRET ) && '' !== UPLOADWRITER_GOOGLE_CLIENT_SECRET ) {
			return UPLOADWRITER_GOOGLE_CLIENT_SECRET;
		}
		return (string) TW_Store::get( 'client_secret', '' );
	}

	/** True when client ID/secret come from wp-config constants. */
	public static function google_credentials_from_config() {
		return ( defined( 'UPLOADWRITER_GOOGLE_CLIENT_ID' ) && is_string( UPLOADWRITER_GOOGLE_CLIENT_ID ) && '' !== UPLOADWRITER_GOOGLE_CLIENT_ID )
			&& ( defined( 'UPLOADWRITER_GOOGLE_CLIENT_SECRET' ) && is_string( UPLOADWRITER_GOOGLE_CLIENT_SECRET ) && '' !== UPLOADWRITER_GOOGLE_CLIENT_SECRET );
	}

	public static function get( $key ) {
		if ( 'client_id' === $key ) {
			return self::google_client_id();
		}
		if ( 'client_secret' === $key ) {
			return self::google_client_secret();
		}
		$value = TW_Store::get( $key, '' );
		if ( 'default_time' === $key && '' === (string) $value && TW_Context::is_user() ) {
			$value = TW_Store::get_site( 'default_time', '' );
		}
		if ( ( '' === $value || false === $value || null === $value ) && TW_Context::is_user() && in_array( $key, self::USER_SITE_FALLBACK, true ) ) {
			$assigned_key = 'assigned_' . $key;
			$assigned     = TW_Store::get( $assigned_key, '' );
			if ( '' !== $assigned && false !== $assigned && null !== $assigned ) {
				$value = $assigned;
			} else {
				$value = TW_Store::get_site( $key, '' );
			}
		}
		if ( 'model' === $key && '' === $value ) {
			return TW_DEFAULT_MODEL;
		}
		if ( 'image_model' === $key && '' === $value ) {
			return TW_DEFAULT_IMAGE_MODEL;
		}
		if ( 'openai_image_model' === $key && '' === $value ) {
			return TW_DEFAULT_OPENAI_IMAGE_MODEL;
		}
		if ( 'openai_model' === $key && '' === $value ) {
			return TW_DEFAULT_OPENAI_MODEL;
		}
		if ( 'text_provider' === $key ) {
			$value = (string) $value;
			return isset( self::TEXT_PROVIDERS[ $value ] ) ? $value : 'openai';
		}
		if ( 'image_provider' === $key ) {
			$value = (string) $value;
			return isset( self::IMAGE_PROVIDERS[ $value ] ) ? $value : TW_DEFAULT_IMAGE_PROVIDER;
		}
		if ( in_array( $key, self::IDENTITY_KEYS, true ) ) {
			return self::normalize_identity_value( $key, (string) $value );
		}
		if ( 'prompt' === $key ) {
			if ( '' === trim( (string) $value ) ) {
				return self::default_prompt();
			}
			// The site connection is utf8, which cannot store the 4-byte stop-sign emoji.
			$id = self::identity();
			$heading = $id['chapters_heading'] !== '' ? $id['chapters_heading'] : self::IDENTITY_EXAMPLES['chapters_heading'];
			$broken  = preg_replace( '/^🛑|🛑$/u', '?', $heading );
			$value   = str_replace( (string) $broken, $heading, (string) $value );
			$value   = str_replace(
				'? THE CERTIFIED CHRONO SLOP BREAKDOWN ?',
				'🛑 THE CERTIFIED CHRONO SLOP BREAKDOWN 🛑',
				$value
			);
			return $value;
		}
		if ( 'thumb_prompt' === $key && '' === trim( (string) $value ) ) {
			return self::default_thumb_prompt();
		}
		if ( 'thumb_render_prompt' === $key && '' === trim( (string) $value ) ) {
			return self::default_thumb_render_prompt();
		}
		if ( isset( self::DEFAULTS[ $key ] ) && '' === (string) $value ) {
			return self::DEFAULTS[ $key ];
		}
		return $value;
	}

	public static function set( $key, $value ) {
		TW_Store::set( $key, $value );
	}

	/**
	 * True when $tz is a usable zone string: IANA id or WordPress manual offset (UTC±N).
	 *
	 * @param string $tz
	 * @return bool
	 */
	public static function is_valid_timezone( $tz ) {
		$tz = (string) $tz;
		if ( '' === $tz ) {
			return false;
		}
		try {
			self::timezone_object( $tz );
			return true;
		} catch ( Exception $e ) {
			return false;
		}
	}

	/**
	 * Build a DateTimeZone from an IANA id or WordPress "UTC±N" manual offset.
	 *
	 * @param string $tz
	 * @return DateTimeZone
	 * @throws Exception When $tz cannot be parsed.
	 */
	public static function timezone_object( $tz ) {
		$tz = (string) $tz;
		if ( preg_match( '/^UTC([+-])(\d+)(?:\.(\d+))?$/', $tz, $m ) ) {
			$sign  = $m[1];
			$hours = (int) $m[2];
			$frac  = isset( $m[3] ) ? (float) ( '0.' . $m[3] ) : 0.0;
			$mins  = (int) round( $frac * 60 );
			return new DateTimeZone( sprintf( '%s%02d:%02d', $sign, $hours, $mins ) );
		}
		return new DateTimeZone( $tz );
	}

	/**
	 * Account timezone for schedule parse/display.
	 * User meta → site tw_timezone option → WordPress Settings → General.
	 *
	 * @return string IANA id or UTC±offset (e.g. Europe/London).
	 */
	public static function timezone_string() {
		if ( TW_Context::is_user() ) {
			$user = (string) get_user_meta( TW_Context::user_id(), 'tw_timezone', true );
			if ( self::is_valid_timezone( $user ) ) {
				return $user;
			}
		}
		$site = (string) get_option( 'tw_timezone', '' );
		if ( self::is_valid_timezone( $site ) ) {
			return $site;
		}
		return wp_timezone_string();
	}

	/**
	 * DateTimeZone for schedule parse/display (account → site → WP).
	 *
	 * @return DateTimeZone
	 */
	public static function user_timezone() { return self::timezone(); }

	public static function timezone() {
		try {
			return self::timezone_object( self::timezone_string() );
		} catch ( Exception $e ) {
			return wp_timezone();
		}
	}

	/**
	 * Sanitize a posted timezone; empty or invalid falls back to current resolved value.
	 *
	 * @param string $tz Raw posted value.
	 * @return string Valid zone string.
	 */
	public static function sanitize_timezone( $tz ) {
		$tz = sanitize_text_field( (string) $tz );
		return self::is_valid_timezone( $tz ) ? $tz : self::timezone_string();
	}

	/** Front-end user is ready when they have at least one AI key (own, admin-assigned, or site fallback). */
	public static function user_has_ai_key() {
		return '' !== (string) self::get( 'gemini_key' ) || '' !== (string) self::get( 'openai_key' );
	}

	/**
	 * Where the effective key came from for UI copy.
	 *
	 * @param string $key gemini_key|openai_key
	 * @return string own|assigned|site|none
	 */
	public static function key_source( $key ) {
		if ( ! in_array( $key, array( 'gemini_key', 'openai_key' ), true ) ) {
			return 'none';
		}
		if ( TW_Store::has_own( $key ) ) {
			return 'own';
		}
		if ( TW_Context::is_user() && TW_Store::has_own( 'assigned_' . $key ) ) {
			return 'assigned';
		}
		$site = TW_Store::get_site( $key, '' );
		if ( is_string( $site ) && '' !== $site ) {
			return 'site';
		}
		return 'none';
	}

	/**
	 * Save admin-assigned AI keys / preferred model from Users → Edit.
	 *
	 * @param int   $user_id
	 * @param array $post
	 */
	public static function save_assigned_ai_from_post( $user_id, array $post ) {
		$user_id = (int) $user_id;
		if ( $user_id < 1 ) {
			return;
		}

		$gemini = sanitize_text_field( wp_unslash( $post['tw_assigned_gemini_key'] ?? '' ) );
		if ( ! empty( $post['tw_clear_assigned_gemini_key'] ) ) {
			TW_Store::delete_for_user( $user_id, 'assigned_gemini_key' );
		} elseif ( '' !== $gemini ) {
			TW_Store::set_for_user( $user_id, 'assigned_gemini_key', $gemini );
		}

		$openai = sanitize_text_field( wp_unslash( $post['tw_assigned_openai_key'] ?? '' ) );
		if ( ! empty( $post['tw_clear_assigned_openai_key'] ) ) {
			TW_Store::delete_for_user( $user_id, 'assigned_openai_key' );
		} elseif ( '' !== $openai ) {
			TW_Store::set_for_user( $user_id, 'assigned_openai_key', $openai );
		}

		$provider = sanitize_text_field( wp_unslash( $post['tw_assigned_text_provider'] ?? '' ) );
		if ( isset( self::TEXT_PROVIDERS[ $provider ] ) ) {
			TW_Store::set_for_user( $user_id, 'assigned_text_provider', $provider );
		} elseif ( array_key_exists( 'tw_assigned_text_provider', $post ) && '' === $provider ) {
			TW_Store::delete_for_user( $user_id, 'assigned_text_provider' );
		}

		$model = self::sanitize_model( 'gemini', wp_unslash( $post['tw_assigned_model'] ?? '' ), true );
		if ( '' === $model ) {
			TW_Store::delete_for_user( $user_id, 'assigned_model' );
		} else {
			TW_Store::set_for_user( $user_id, 'assigned_model', $model );
		}

		$openai_model = self::sanitize_model( 'openai', wp_unslash( $post['tw_assigned_openai_model'] ?? '' ), true );
		if ( '' === $openai_model ) {
			TW_Store::delete_for_user( $user_id, 'assigned_openai_model' );
		} else {
			TW_Store::set_for_user( $user_id, 'assigned_openai_model', $openai_model );
		}
	}

	public static function save_from_post( array $post ) {
		// When credentials live in wp-config, ignore posted Client ID / Secret.
		if ( ! self::google_credentials_from_config() ) {
			self::set( 'client_id', sanitize_text_field( wp_unslash( $post['tw_client_id'] ?? '' ) ) );

			// Keep stored secrets when the field is submitted blank (we never echo them back into the form).
			$secret = sanitize_text_field( wp_unslash( $post['tw_client_secret'] ?? '' ) );
			if ( '' !== $secret ) {
				self::set( 'client_secret', $secret );
			}
		}
		$gemini = sanitize_text_field( wp_unslash( $post['tw_gemini_key'] ?? '' ) );
		if ( '' !== $gemini ) {
			self::set( 'gemini_key', $gemini );
		}
		$openai = sanitize_text_field( wp_unslash( $post['tw_openai_key'] ?? '' ) );
		if ( '' !== $openai ) {
			self::set( 'openai_key', $openai );
		}
		self::set( 'openai_model', self::sanitize_model( 'openai', wp_unslash( $post['tw_openai_model'] ?? '' ) ) );
		self::set( 'model', self::sanitize_model( 'gemini', wp_unslash( $post['tw_model'] ?? '' ) ) );

		$provider = sanitize_text_field( wp_unslash( $post['tw_image_provider'] ?? '' ) );
		self::set( 'image_provider', isset( self::IMAGE_PROVIDERS[ $provider ] ) ? $provider : TW_DEFAULT_IMAGE_PROVIDER );

		$image_model = sanitize_text_field( wp_unslash( $post['tw_image_model'] ?? '' ) );
		self::set( 'image_model', '' === $image_model ? TW_DEFAULT_IMAGE_MODEL : $image_model );

		$openai_image_model = sanitize_text_field( wp_unslash( $post['tw_openai_image_model'] ?? '' ) );
		self::set( 'openai_image_model', '' === $openai_image_model ? TW_DEFAULT_OPENAI_IMAGE_MODEL : $openai_image_model );

		$quality = sanitize_text_field( wp_unslash( $post['tw_openai_image_quality'] ?? '' ) );
		self::set( 'openai_image_quality', isset( self::OPENAI_QUALITIES[ $quality ] ) ? $quality : self::DEFAULTS['openai_image_quality'] );

		$intensity = sanitize_text_field( wp_unslash( $post['tw_thumb_enhance_intensity'] ?? '' ) );
		self::set(
			'thumb_enhance_intensity',
			isset( self::THUMB_ENHANCE_LEVELS[ $intensity ] ) ? $intensity : self::DEFAULTS['thumb_enhance_intensity']
		);

		// Site-only gate: off by default so AI thumbnails stay admin-only until ready.
		self::set( 'thumb_ai_for_users', empty( $post['tw_thumb_ai_for_users'] ) ? '' : '1' );

		// Site-only gate: new signups wait for approval and notify hello@uploadwriter.com.
		self::set( 'beta_access', empty( $post['tw_beta_access'] ) ? '' : '1' );

		$tz = sanitize_text_field( wp_unslash( $post['tw_timezone'] ?? '' ) );
		if ( self::is_valid_timezone( $tz ) ) {
			update_option( 'tw_timezone', $tz, false );
		} elseif ( array_key_exists( 'tw_timezone', $post ) && '' === $tz ) {
			delete_option( 'tw_timezone' );
		}

		$time = sanitize_text_field( wp_unslash( $post['tw_default_time'] ?? '' ) );
		self::set( 'default_time', preg_match( '/^\d{2}:\d{2}$/', $time ) ? $time : self::DEFAULTS['default_time'] );
		$lang = sanitize_text_field( wp_unslash( $post['tw_default_language'] ?? '' ) );
		self::set( 'default_language', isset( self::LANGUAGES[ $lang ] ) ? $lang : 'en' );
		$cat = sanitize_text_field( wp_unslash( $post['tw_default_category'] ?? '' ) );
		self::set( 'default_category', isset( self::CATEGORIES[ $cat ] ) ? $cat : '20' );

		// Channel identity + voice prompts are saved only on the front-end account form.
	}

	public static function is_configured() {
		if ( TW_Context::is_user() ) {
			return self::get( 'client_id' ) && self::get( 'client_secret' ) && self::user_has_ai_key() && self::identity_complete();
		}
		return self::get( 'client_id' ) && self::get( 'client_secret' ) && self::get( 'gemini_key' ) && self::identity_complete();
	}

	/** Label for the active thumbnail image provider. */
	public static function image_provider_label() {
		$provider = self::get( 'image_provider' );
		return self::IMAGE_PROVIDERS[ $provider ] ?? $provider;
	}

	/** True when non-admin UploadWriter users may use AI thumbnail brief/create. */
	public static function thumb_ai_for_users() {
		return '1' === (string) self::get( 'thumb_ai_for_users' );
	}

	/** True when new signups need approval before using the app. */
	public static function beta_access() {
		return '1' === (string) self::get( 'beta_access' );
	}
}

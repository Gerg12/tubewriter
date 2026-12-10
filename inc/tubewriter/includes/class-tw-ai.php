<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gemini calls. The editable voice prompt goes first, then a fixed output contract
 * so the plugin always gets JSON it can parse. Thumbnail methods use vision and
 * a separate image model. They never write to YouTube.
 */
class TW_AI {

	const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';

	/** @var array|null Last token usage from Gemini or OpenAI. */
	private static $last_usage = null;

	/** @return array|null */
	public static function last_usage() {
		return self::$last_usage;
	}

	private static function remember_usage( array $usage ) {
		self::$last_usage = $usage;
	}

	/** Structured package JSON for generateContent (titles, body, chapters, tags, hashtags). */
	const PACKAGE_SCHEMA = array(
		'type'       => 'OBJECT',
		'properties' => array(
			'titles'           => array(
				'type'  => 'ARRAY',
				'items' => array( 'type' => 'STRING' ),
			),
			'suggested_title'  => array( 'type' => 'STRING' ),
			'body'             => array( 'type' => 'STRING' ),
			'chapters_heading' => array( 'type' => 'STRING' ),
			'chapters'         => array(
				'type'  => 'ARRAY',
				'items' => array(
					'type'       => 'OBJECT',
					'properties' => array(
						'time'  => array( 'type' => 'STRING' ),
						'label' => array( 'type' => 'STRING' ),
					),
					'required'   => array( 'time', 'label' ),
				),
			),
			'tags'             => array(
				'type'  => 'ARRAY',
				'items' => array( 'type' => 'STRING' ),
			),
			'hashtags'         => array(
				'type'  => 'ARRAY',
				'items' => array( 'type' => 'STRING' ),
			),
		),
		'required'   => array( 'titles', 'suggested_title', 'body', 'chapters', 'tags', 'hashtags' ),
	);

	/** JSON contract appended after the channel voice prompt. Built from identity. */
	private static function output_contract() {
		$id      = TW_Settings::identity();
		$warning = $id['warning_title'] !== '' ? $id['warning_title'] : 'channel warning block';
		$close   = $id['warning_close'] !== '' ? $id['warning_close'] : 'the configured closing line';
		return "\n\n=== OUTPUT FORMAT (required, do not ignore) ===\n"
			. "Respond with ONLY a JSON object, no markdown fences, using exactly these keys:\n"
			. "{\n"
			. "  \"titles\": [\"5 title options\"],\n"
			. "  \"suggested_title\": \"the best of the five\",\n"
			. "  \"body\": \"the full opening walkthrough plus the complete {$warning}, with a blank line between them. Write the whole video, not a short summary. Include the warning through the exact closing line '{$close}'. Do NOT put chapters or hashtags in here. The assembled description (body + chapters + hashtags) may use up to 5000 characters. Do not cut the walkthrough short to save space.\",\n"
			. "  \"chapters_heading\": \"the heading line that goes above the chapter list, or an empty string\",\n"
			. "  \"chapters\": [{\"time\": \"0:00\", \"label\": \"Chapter label\"}],\n"
			. "  \"tags\": [\"4 to 6 tags, max 8, no # symbols\"],\n"
			. "  \"hashtags\": [\"#Game\", \"#Topic\", \"#Brand\"]\n"
			. "}\n"
			. "Rules: the first chapter time MUST be \"0:00\". Times use m:ss (or h:mm:ss past one hour). Chapters must come from real timestamps in the transcript, the starting description or the creator notes, and stay inside the video length. If none of those contain timestamps, return \"chapters\": [] and never invent times. No < or > characters anywhere. Never use an em dash or en dash (– or —); use a comma, period, colon, or hyphen instead.\n"
			. "The STARTING TITLE and STARTING DESCRIPTION are the creator's starting point. If the starting title is just a date or filename (like \"2026 10 01 19 19 26\"), ignore it. When there is no transcript, build the package from the starting title, starting description and notes, and stay close to what they say.\n"
			. "The STARTING DESCRIPTION is also context. Keep any links, social handles, sponsor or affiliate lines, credits and \"watch next\" lines from it in the new body (near the end of the body) unless the creator notes say to drop them. Use its facts about the match when there is no transcript.";
	}

	const THUMB_DESCRIBE_CONTRACT = <<<'TXT'

=== OUTPUT FORMAT (required, do not ignore) ===
Respond with ONLY a JSON object, no markdown fences, using exactly these keys:
{
  "composition": "Picture-in-Picture composite. Image 1 is the full-bleed main background. Image 2 is the upper-right picture-in-picture.",
  "base_imagery": "Two or three sentences. Start with The main background features. Image 1 only. Never describe Image 2 here.",
  "inset": "No inset when zero or one screenshot is attached. When Image 2 is attached, a short phrase describing that second shot only. No border sentence.",
  "game_name": "Full official game name only, no word logo",
  "line_1": "2 to 4 word hook, not copied from the title",
  "line_2": "2 to 4 word stake"
}
No markdown. No < or > characters. Do not write the concept document. Do not return one paragraph.
TXT;

	const THUMB_DESCRIBE_SCHEMA = array(
		'type'       => 'OBJECT',
		'properties' => array(
			'composition'  => array( 'type' => 'STRING' ),
			'base_imagery' => array( 'type' => 'STRING' ),
			'inset'        => array( 'type' => 'STRING' ),
			'game_name'    => array( 'type' => 'STRING' ),
			'line_1'       => array( 'type' => 'STRING' ),
			'line_2'       => array( 'type' => 'STRING' ),
		),
		'required'   => array( 'composition', 'base_imagery', 'inset', 'game_name', 'line_1', 'line_2' ),
	);

	/**
	 * Trim transcript for AI: collapse whitespace, drop pure timestamp lines, hard-cap length.
	 * Keeps chapter-friendly times that sit on the same line as speech.
	 */
	public static function clean_transcript_for_ai( $transcript, $max_chars = 24000 ) {
		$text = str_replace( array( "\r\n", "\r" ), "\n", (string) $transcript );
		$lines = preg_split( '/\n+/', $text ) ?: array();
		$out   = array();
		foreach ( $lines as $line ) {
			$line = trim( preg_replace( '/[ \t]+/', ' ', $line ) );
			if ( '' === $line ) {
				continue;
			}
			// Drop filler-only / timestamp-only cue lines.
			if ( preg_match( '/^\d+$/', $line ) ) {
				continue;
			}
			if ( preg_match( '/^\d{1,2}:\d{2}(:\d{2})?([.,]\d+)?\s*(-->|-)\s*\d{1,2}:\d{2}/', $line ) ) {
				continue;
			}
			if ( preg_match( '/^(um+|uh+|ah+|hmm+)\W*$/i', $line ) ) {
				continue;
			}
			$out[] = $line;
		}
		$clean = trim( implode( "\n", $out ) );
		$clean = preg_replace( "/\n{3,}/", "\n\n", $clean );
		$max_chars = max( 2000, (int) $max_chars );
		if ( mb_strlen( $clean ) > $max_chars ) {
			$clean = mb_substr( $clean, 0, $max_chars ) . "\n…[transcript truncated for AI]";
		}
		return $clean;
	}

	/** Shared context block: what's on YouTube now, the notes, and a cleaned transcript. */
	private static function context( array $input ) {
		$transcript = self::clean_transcript_for_ai( $input['transcript'] ?? '' );
		$desc       = mb_substr( trim( (string) ( $input['current_description'] ?? '' ) ), 0, 6000 );
		$notes      = mb_substr( trim( (string) ( $input['notes'] ?? '' ) ), 0, 4000 );
		$game       = trim( (string) ( $input['game_name'] ?? '' ) );
		$game_line  = '' !== $game
			? "GAME NAME (creator-selected — use this exact official name in titles, the opening description sentence, tags, and hashtags; do not substitute another game even if the transcript sounds different):\n" . $game . "\n\n"
			: "GAME NAME: (not set — infer carefully from the starting title, description, notes, and transcript)\n\n";
		return "VIDEO LENGTH: " . ( $input['duration_label'] ?: 'unknown' ) . "\n\n"
			. $game_line
			. "STARTING TITLE: " . ( $input['current_title'] ?: '(none)' ) . "\n\n"
			. "STARTING DESCRIPTION:\n" . ( $desc !== '' ? $desc : '(empty)' ) . "\n\n"
			. "CREATOR NOTES (trust these over everything else):\n" . ( $notes !== '' ? $notes : '(none)' ) . "\n\n"
			. "TRANSCRIPT (cleaned):\n" . ( '' !== $transcript ? $transcript : '(no transcript for this video)' );
	}

	/**
	 * Cache key for a generate package: cleaned inputs + voice prompt + model + provider.
	 *
	 * @param array  $input
	 * @param string $provider gemini|openai
	 * @return string 32-char md5
	 */
	public static function package_cache_key( array $input, $provider = 'gemini' ) {
		$provider = self::text_provider( $provider );
		$model    = ( 'openai' === $provider ) ? TW_Settings::get( 'openai_model' ) : TW_Settings::get( 'model' );
		$voice    = TW_Settings::prompt_for_ai( 'prompt' );
		$blob     = wp_json_encode(
			array(
				't' => self::clean_transcript_for_ai( $input['transcript'] ?? '' ),
				'n' => trim( (string) ( $input['notes'] ?? '' ) ),
				's' => trim( (string) ( $input['current_title'] ?? '' ) ),
				'd' => trim( (string) ( $input['current_description'] ?? '' ) ),
				'g' => trim( (string) ( $input['game_name'] ?? '' ) ),
				'l' => (string) ( $input['duration_label'] ?? '' ),
				'v' => $voice,
				'm' => $model,
				'p' => $provider,
			)
		);
		return md5( (string) $blob );
	}

	/**
	 * @param string $key
	 * @return array|null Parsed package or null.
	 */
	public static function get_cached_package( $key ) {
		$key = preg_replace( '/[^a-f0-9]/', '', (string) $key );
		if ( strlen( $key ) !== 32 ) {
			return null;
		}
		$cached = TW_Store::get( 'ai_pkg_' . $key, null );
		if ( ! is_array( $cached ) || empty( $cached['pkg'] ) || ! is_array( $cached['pkg'] ) ) {
			return null;
		}
		return $cached['pkg'];
	}

	/**
	 * @param string $key
	 * @param array  $pkg
	 */
	public static function set_cached_package( $key, array $pkg ) {
		$key = preg_replace( '/[^a-f0-9]/', '', (string) $key );
		if ( strlen( $key ) !== 32 ) {
			return;
		}
		TW_Store::set(
			'ai_pkg_' . $key,
			array(
				'pkg'  => $pkg,
				'at'   => time(),
			)
		);
	}

	/** First draft from transcript, notes and what's already on YouTube. */
	public static function generate( array $input, $provider = 'gemini', $force = false ) {
		$provider = self::text_provider( $provider );
		$key      = self::package_cache_key( $input, $provider );
		if ( ! $force ) {
			$hit = self::get_cached_package( $key );
			if ( is_array( $hit ) ) {
				self::$last_usage = array(
					'provider'     => $provider,
					'model'        => 'cache',
					'prompt'       => 0,
					'completion'   => 0,
					'total'        => 0,
					'reused_cache' => 1,
					'from_cache'   => 1,
				);
				return $hit;
			}
		}
		$pkg = self::call( self::context( $input ), null, false, $provider );
		if ( ! is_wp_error( $pkg ) && is_array( $pkg ) ) {
			self::set_cached_package( $key, $pkg );
		}
		return $pkg;
	}

	/** Apply a tweak request to the current package. Returns a full new package. */
	public static function revise( array $input, array $current, $instruction, $provider = 'gemini' ) {
		$user = self::context( $input ) . "\n\n"
			. "CURRENT PACKAGE (JSON):\n" . wp_json_encode( $current, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) . "\n\n"
			. "CHANGE REQUEST FROM THE CREATOR:\n" . trim( $instruction ) . "\n\n"
			. 'Apply only that change. Keep everything else the same unless the change requires otherwise. Return the full package in the required JSON format.';

		return self::call( $user, null, false, $provider );
	}

	/** gemini or openai. Anything else stays on Gemini. */
	public static function text_provider( $provider ) {
		$provider = sanitize_key( (string) $provider );
		return in_array( $provider, array( 'gemini', 'openai' ), true ) ? $provider : 'gemini';
	}

	/**
	 * Suggest an SEO-friendly playlist title and description.
	 *
	 * @return array{title: string, description: string}|WP_Error
	 */
	public static function playlist( $rough_name, array $input ) {
		$channel = get_option( 'tw_channel' );
		$system  = 'You write YouTube playlist titles and descriptions that rank in YouTube search for the channel "'
			. ( $channel['title'] ?? 'this channel' ) . '". '
			. 'Title: under 60 characters, game name first, then what the playlist is (mode, series, theme). No clickbait, no em dashes, no en dashes, no < or >. '
			. 'Description: 2 to 3 natural sentences, under 600 characters, that say what viewers get and naturally include the game name and the main search terms. '
			. 'Respond with ONLY JSON: {"title": "...", "description": "..."}';
		$user    = "ROUGH PLAYLIST NAME FROM THE CREATOR: " . ( trim( $rough_name ) ?: '(none, infer from the video)' ) . "\n\n"
			. "VIDEO THIS PLAYLIST STARTS WITH:\n"
			. 'Title: ' . ( $input['title'] ?? '' ) . "\n"
			. 'Description: ' . mb_substr( (string) ( $input['description'] ?? '' ), 0, 1500 );

		$json = self::call( $user, $system, true );
		if ( is_wp_error( $json ) ) {
			return $json;
		}
		return array(
			'title'       => TW_Validator::clean_text( mb_substr( (string) ( $json['title'] ?? '' ), 0, 150 ) ),
			'description' => TW_Validator::clean_text( mb_substr( (string) ( $json['description'] ?? '' ), 0, 5000 ) ),
		);
	}

	/**
	 * Proven headline color combos for busy gameplay thumbs.
	 * Built from WCAG contrast pairs + gaming/CTR studies: luminance first,
	 * black outline so letters measure against dark, accent for Line 2 only.
	 * weight = relative odds when the editor leaves Color look on Proven (auto).
	 *
	 * @return array<string, array{label: string, why: string, line1: string, line2: string, stroke: string, effect: string, weight: int}>
	 */
	public static function thumb_color_presets() {
		return array(
			'white_yellow_fire'    => array(
				'label'  => 'White + yellow fire',
				'why'    => 'Highest measured contrast (white/yellow on dark). Gaming urgency staple.',
				'line1'  => '#FFFFFF',
				'line2'  => '#FFE600',
				'stroke' => '#FF4500',
				'effect' => 'distressed_block',
				'weight' => 4,
			),
			'white_gold_navy'      => array(
				'label'  => 'White + gold navy',
				'why'    => 'White on navy ~16:1, gold accent ~11:1. Authority without pure black.',
				'line1'  => '#FFFFFF',
				'line2'  => '#FFD400',
				'stroke' => '#0B1F4B',
				'effect' => 'clean_impact',
				'weight' => 3,
			),
			'white_deep_red'       => array(
				'label'  => 'White + deep red',
				'why'    => 'White on deep red (~6.5:1), not pure red (fails). Drama / high stakes.',
				'line1'  => '#FFFFFF',
				'line2'  => '#FF3B3B',
				'stroke' => '#C00000',
				'effect' => 'distressed_block',
				'weight' => 3,
			),
			'white_neon_green'     => array(
				'label'  => 'White + neon green',
				'why'    => 'Neon green on dark ~15:1. Dominant gaming accent in feed studies.',
				'line1'  => '#FFFFFF',
				'line2'  => '#39FF14',
				'stroke' => '#0A3D00',
				'effect' => 'neon_glow',
				'weight' => 3,
			),
			'white_electric_cyan'  => array(
				'label'  => 'White + electric cyan',
				'why'    => 'Cyan/teal accent for tech-feel; differentiates from lime-heavy gaming feeds.',
				'line1'  => '#FFFFFF',
				'line2'  => '#00E5FF',
				'stroke' => '#0050A0',
				'effect' => 'neon_glow',
				'weight' => 3,
			),
			'black_on_yellow'      => array(
				'label'  => 'Black on yellow',
				'why'    => 'Black/yellow ~19.5:1 reverse. Reads as a sticker / warning badge.',
				'line1'  => '#111111',
				'line2'  => '#111111',
				'stroke' => '#FFE600',
				'effect' => 'sticker_cut',
				'weight' => 0,
			),
			'yellow_cyan_split'    => array(
				'label'  => 'Yellow + cyan split',
				'why'    => 'Warm Line 1 + cool Line 2. Both light fills keep luminance high on dark scenes.',
				'line1'  => '#FFE600',
				'line2'  => '#00E5FF',
				'stroke' => '#111111',
				'effect' => 'clean_impact',
				'weight' => 2,
			),
			'cream_crimson'        => array(
				'label'  => 'Cream + crimson',
				'why'    => 'Cream title + crimson stake on deep stroke. Tension without pure-red contrast fail.',
				'line1'  => '#FFF4E8',
				'line2'  => '#FF2A2A',
				'stroke' => '#6B0000',
				'effect' => 'comic_pop',
				'weight' => 2,
			),
			'white_hot_magenta'    => array(
				'label'  => 'White + hot magenta',
				'why'    => 'White primary + magenta accent. Feed pop when warm reds already dominate.',
				'line1'  => '#FFFFFF',
				'line2'  => '#FF2BD6',
				'stroke' => '#6B00A8',
				'effect' => 'neon_glow',
				'weight' => 2,
			),
			'white_alert_orange'   => array(
				'label'  => 'White + alert orange',
				'why'    => 'Orange/yellow urgency accents; white Line 1 keeps the 7:1+ readability target.',
				'line1'  => '#FFFFFF',
				'line2'  => '#FF7A00',
				'stroke' => '#FFE600',
				'effect' => 'distressed_block',
				'weight' => 2,
			),
			'yellow_black_impact'  => array(
				'label'  => 'Yellow + black impact',
				'why'    => 'Yellow title on dark with black outer stack. Near-max WCAG contrast.',
				'line1'  => '#FFE600',
				'line2'  => '#FFFFFF',
				'stroke' => '#111111',
				'effect' => 'clean_impact',
				'weight' => 3,
			),
			'white_lime_toxic'     => array(
				'label'  => 'White + toxic lime',
				'why'    => 'Acid lime stake for loot / hazard beats. Stays light-on-dark.',
				'line1'  => '#FFFFFF',
				'line2'  => '#B8FF00',
				'stroke' => '#3D5A00',
				'effect' => 'neon_glow',
				'weight' => 2,
			),
			'white_sky_blue'       => array(
				'label'  => 'White + sky blue',
				'why'    => 'Cool readable accent for vehicles / daytime maps.',
				'line1'  => '#FFFFFF',
				'line2'  => '#7AD7FF',
				'stroke' => '#1240A0',
				'effect' => 'clean_impact',
				'weight' => 2,
			),
			'white_amber_warn'     => array(
				'label'  => 'White + amber warn',
				'why'    => 'Amber stake for caution / fail moments without going full red.',
				'line1'  => '#FFFFFF',
				'line2'  => '#FFC107',
				'stroke' => '#A05A00',
				'effect' => 'distressed_block',
				'weight' => 2,
			),
			'ice_white_navy'       => array(
				'label'  => 'Ice + navy',
				'why'    => 'Ice fill + navy outer. Strong on snow / night city screenshots.',
				'line1'  => '#F2FBFF',
				'line2'  => '#9AD4FF',
				'stroke' => '#0B1F4B',
				'effect' => 'chrome_bevel',
				'weight' => 2,
			),
			'white_violet_surge'   => array(
				'label'  => 'White + violet surge',
				'why'    => 'Violet accent for bosses / supernatural beats.',
				'line1'  => '#FFFFFF',
				'line2'  => '#C77DFF',
				'stroke' => '#5A189A',
				'effect' => 'neon_glow',
				'weight' => 2,
			),
			'black_on_cyan'        => array(
				'label'  => 'Black on cyan',
				'why'    => 'Sticker reverse with cyan border. High luminance flip for busy greens.',
				'line1'  => '#111111',
				'line2'  => '#111111',
				'stroke' => '#00E5FF',
				'effect' => 'sticker_cut',
				'weight' => 0,
			),
			'black_on_lime'        => array(
				'label'  => 'Black on lime',
				'why'    => 'Sticker reverse with lime border. Cuts through dark foliage scenes.',
				'line1'  => '#111111',
				'line2'  => '#111111',
				'stroke' => '#B8FF00',
				'effect' => 'sticker_cut',
				'weight' => 0,
			),
			'white_coral_pop'      => array(
				'label'  => 'White + coral pop',
				'why'    => 'Coral stake warmer than pure red; still pops on teal water scenes.',
				'line1'  => '#FFFFFF',
				'line2'  => '#FF6F61',
				'stroke' => '#8B1E00',
				'effect' => 'comic_pop',
				'weight' => 2,
			),
			'gold_white_chrome'    => array(
				'label'  => 'Gold + white chrome',
				'why'    => 'Gold title with white stake. Loot / rank / prestige signal.',
				'line1'  => '#FFD700',
				'line2'  => '#FFFFFF',
				'stroke' => '#5C3B00',
				'effect' => 'chrome_bevel',
				'weight' => 2,
			),
			'white_mint_clean'     => array(
				'label'  => 'White + mint clean',
				'why'    => 'Mint stake for heal / success beats without neon green overload.',
				'line1'  => '#FFFFFF',
				'line2'  => '#5CFFB0',
				'stroke' => '#007A55',
				'effect' => 'clean_impact',
				'weight' => 2,
			),
			'yellow_red_siren'     => array(
				'label'  => 'Yellow + red siren',
				'why'    => 'Yellow title + deep-red stake. Alarm without white-on-pure-red fail.',
				'line1'  => '#FFE600',
				'line2'  => '#FF2A2A',
				'stroke' => '#7A0000',
				'effect' => 'distressed_block',
				'weight' => 2,
			),
			'white_steel_blue'     => array(
				'label'  => 'White + steel blue',
				'why'    => 'Muted steel accent for milsim / tactics without neon noise.',
				'line1'  => '#FFFFFF',
				'line2'  => '#8FB8FF',
				'stroke' => '#1E3A5F',
				'effect' => 'clean_impact',
				'weight' => 2,
			),
			'cream_emerald'        => array(
				'label'  => 'Cream + emerald',
				'why'    => 'Warm cream title + emerald stake. Soft contrast for lush maps.',
				'line1'  => '#FFF4E8',
				'line2'  => '#00C853',
				'stroke' => '#004D28',
				'effect' => 'comic_pop',
				'weight' => 1,
			),
			'white_hot_pink'       => array(
				'label'  => 'White + hot pink',
				'why'    => 'Hot pink stake for chaos / meme energy while title stays max-readable.',
				'line1'  => '#FFFFFF',
				'line2'  => '#FF4DA6',
				'stroke' => '#8B004D',
				'effect' => 'neon_glow',
				'weight' => 2,
			),
			'cyan_yellow_arcade'   => array(
				'label'  => 'Cyan + yellow arcade',
				'why'    => 'Cool title + warm stake. Arcade / retro energy, both light fills.',
				'line1'  => '#00E5FF',
				'line2'  => '#FFE600',
				'stroke' => '#111111',
				'effect' => 'neon_glow',
				'weight' => 2,
			),
			'white_blood_orange'   => array(
				'label'  => 'White + blood orange',
				'why'    => 'Blood-orange stake between red and amber. Strong on dusk screenshots.',
				'line1'  => '#FFFFFF',
				'line2'  => '#FF4D00',
				'stroke' => '#7A1A00',
				'effect' => 'distressed_block',
				'weight' => 2,
			),
			'black_on_white'       => array(
				'label'  => 'Black on white',
				'why'    => 'Maximum reverse sticker. Use when the scene is already very dark.',
				'line1'  => '#111111',
				'line2'  => '#111111',
				'stroke' => '#FFFFFF',
				'effect' => 'sticker_cut',
				'weight' => 0,
			),
			'white_teal_depth'     => array(
				'label'  => 'White + teal depth',
				'why'    => 'Teal stake for water / sci-fi hubs. Differentiates from cyan-heavy neighbors.',
				'line1'  => '#FFFFFF',
				'line2'  => '#2EC4B6',
				'stroke' => '#0A4F4A',
				'effect' => 'clean_impact',
				'weight' => 2,
			),
			'lemon_violet_clash'   => array(
				'label'  => 'Lemon + violet clash',
				'why'    => 'Complementary warm/cool split for maximum hue contrast at phone size.',
				'line1'  => '#FFF44F',
				'line2'  => '#B388FF',
				'stroke' => '#2D0060',
				'effect' => 'comic_pop',
				'weight' => 1,
			),
		);
	}

	/**
	 * Headline treatment recipes. Auto uses the combo's paired effect when Effect is Proven (auto).
	 *
	 * @return array<string, array{label: string, line1: string, line2: string}>
	 */
	public static function thumb_effect_presets() {
		return array(
			'distressed_block' => array(
				'label' => 'Distressed block',
				'line1' => 'heavy condensed distressed lettering, thick black inner outline, colored outer stroke, hard drop shadow',
				'line2' => 'matching distressed condensed lettering, thick black outline, strong drop shadow',
			),
			'clean_impact'     => array(
				'label' => 'Clean impact',
				'line1' => 'clean ultra-bold condensed sans, thick black outline, soft colored outer glow, hard drop shadow',
				'line2' => 'clean bold condensed sans, thick black outline, matching soft glow',
			),
			'neon_glow'        => array(
				'label' => 'Neon glow',
				'line1' => 'bold condensed fill with a bright neon outer glow and a thin dark core outline',
				'line2' => 'bold condensed fill with a matching neon glow and thin dark outline',
			),
			'sticker_cut'      => array(
				'label' => 'Sticker cut',
				'line1' => 'thick sticker border (white then black), soft drop shadow, slight dynamic tilt',
				'line2' => 'matching sticker border and soft drop shadow',
			),
			'chrome_bevel'     => array(
				'label' => 'Chrome bevel',
				'line1' => 'metallic bevel fill feel, dark outline, bright rim light, strong shadow',
				'line2' => 'matching metallic accent fill with dark outline and rim light',
			),
			'comic_pop'        => array(
				'label' => 'Comic pop',
				'line1' => 'extra-heavy comic outline, soft shadow plate behind the words, bold solid fill',
				'line2' => 'extra-heavy comic outline with matching shadow plate',
			),
		);
	}

	/**
	 * Weighted pick from proven combos (higher weight = more often when auto).
	 * Skips $exclude when possible so consecutive auto picks vary.
	 *
	 * @param string $exclude Preset key to avoid (last used).
	 * @return string Preset key.
	 */
	public static function pick_proven_color_preset( $exclude = '' ) {
		$colors  = self::thumb_color_presets();
		$exclude = sanitize_key( (string) $exclude );
		$bag     = array();
		foreach ( $colors as $key => $pack ) {
			$n = (int) ( $pack['weight'] ?? 0 );
			// weight 0 = manual-only (kept out of Proven auto).
			if ( $n <= 0 ) {
				continue;
			}
			if ( $exclude && $key === $exclude ) {
				continue;
			}
			for ( $i = 0; $i < $n; $i++ ) {
				$bag[] = $key;
			}
		}
		if ( ! $bag ) {
			foreach ( $colors as $key => $pack ) {
				if ( (int) ( $pack['weight'] ?? 0 ) > 0 ) {
					return $key;
				}
			}
			$keys = array_keys( $colors );
			return $keys ? $keys[0] : 'white_yellow_fire';
		}
		return $bag[ wp_rand( 0, count( $bag ) - 1 ) ];
	}

	/**
	 * True when a brief still has the old locked white/orange typography sentence.
	 *
	 * @param string $description
	 * @return bool
	 */
	public static function brief_has_stale_typography( $description ) {
		return (bool) preg_match(
			'/Line 1 is white distressed heavy condensed lettering/i',
			(string) $description
		);
	}

	/**
	 * Resolve Proven (auto) / preset / color overrides into concrete headline styling.
	 *
	 * @param array $request Keys: preset, effect, line1, line2, stroke, exclude (hex or empty).
	 * @return array{preset: string, effect: string, line1: string, line2: string, stroke: string, label: string, sentence: string}
	 */
	public static function resolve_thumb_style( array $request = array() ) {
		$colors  = self::thumb_color_presets();
		$effects = self::thumb_effect_presets();
		$preset  = sanitize_key( (string) ( $request['preset'] ?? 'random' ) );
		$effect  = sanitize_key( (string) ( $request['effect'] ?? 'random' ) );
		$exclude = sanitize_key( (string) ( $request['exclude'] ?? '' ) );
		$auto_preset = ( '' === $preset || 'random' === $preset || 'auto' === $preset || 'custom' === $preset || ! isset( $colors[ $preset ] ) );
		$auto_effect = ( '' === $effect || 'random' === $effect || 'auto' === $effect || ! isset( $effects[ $effect ] ) );

		if ( $auto_preset ) {
			$preset = self::pick_proven_color_preset( $exclude );
		}

		$pack = $colors[ $preset ];
		// Auto effect follows the combo's paired treatment (not a separate dice roll).
		if ( $auto_effect ) {
			$paired = sanitize_key( (string) ( $pack['effect'] ?? 'distressed_block' ) );
			$effect = isset( $effects[ $paired ] ) ? $paired : 'distressed_block';
		}

		$fx  = $effects[ $effect ];
		$l1  = self::sanitize_hex_color( (string) ( $request['line1'] ?? '' ), $pack['line1'] );
		$l2  = self::sanitize_hex_color( (string) ( $request['line2'] ?? '' ), $pack['line2'] );
		$out = self::sanitize_hex_color( (string) ( $request['stroke'] ?? '' ), $pack['stroke'] );

		$sentence = 'Line 1 fill is ' . $l1 . ' with ' . $fx['line1']
			. ' using outer accent ' . $out . '. Line 2 fill is ' . $l2
			. ' with ' . $fx['line2'] . '. Keep a thick black inner outline on both lines'
			. ' so the letters stay readable on busy gameplay (measure contrast against the outline, not the photo).'
			. ' Do not default to a different palette than the colors named here.'
			. ' Exact wording only — no paraphrase.';

		return array(
			'preset'   => $preset,
			'effect'   => $effect,
			'line1'    => $l1,
			'line2'    => $l2,
			'stroke'   => $out,
			'label'    => $pack['label'] . ' · ' . $fx['label'],
			'why'      => (string) ( $pack['why'] ?? '' ),
			'sentence' => $sentence,
		);
	}

	/**
	 * True when the editor picked a preset, effect, or color (not all Random/empty).
	 *
	 * @param array $request
	 * @return bool
	 */
	public static function thumb_style_request_is_explicit( array $request ) {
		if ( ! $request ) {
			return false;
		}
		$preset = sanitize_key( (string) ( $request['preset'] ?? 'random' ) );
		$effect = sanitize_key( (string) ( $request['effect'] ?? 'random' ) );
		$colors = self::thumb_color_presets();
		$fx     = self::thumb_effect_presets();
		if ( '' !== $preset && 'random' !== $preset && 'auto' !== $preset && isset( $colors[ $preset ] ) ) {
			return true;
		}
		if ( '' !== $effect && 'random' !== $effect && 'auto' !== $effect && isset( $fx[ $effect ] ) ) {
			return true;
		}
		foreach ( array( 'line1', 'line2', 'stroke' ) as $key ) {
			$hex = strtoupper( trim( (string) ( $request[ $key ] ?? '' ) ) );
			if ( preg_match( '/^#?[0-9A-F]{6}$/', $hex ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param string $hex
	 * @param string $fallback
	 * @return string
	 */
	private static function sanitize_hex_color( $hex, $fallback ) {
		$hex = strtoupper( trim( (string) $hex ) );
		if ( preg_match( '/^#[0-9A-F]{6}$/', $hex ) ) {
			return $hex;
		}
		if ( preg_match( '/^[0-9A-F]{6}$/', $hex ) ) {
			return '#' . $hex;
		}
		$fallback = strtoupper( trim( (string) $fallback ) );
		return preg_match( '/^#[0-9A-F]{6}$/', $fallback ) ? $fallback : '#FFFFFF';
	}

	/**
	 * Pull Line 1 / Line 2 / game name out of a saved brief.
	 *
	 * @param string $description
	 * @return array{line_1: string, line_2: string, game_name: string}
	 */
	public static function parse_thumb_brief_facts( $description ) {
		$description = (string) $description;
		$line1       = '';
		$line2       = '';
		$game        = '';
		if ( preg_match( '/Line 1:\s*([^\n]+)/i', $description, $m ) ) {
			$line1 = trim( (string) $m[1] );
		}
		if ( preg_match( '/Line 2:\s*([^\n]+)/i', $description, $m ) ) {
			$line2 = trim( (string) $m[1] );
		}
		if ( preg_match( '/authentic official\s+(.+?)\s+logo/i', $description, $m ) ) {
			$game = trim( (string) $m[1], " \t." );
		}
		return array(
			'line_1'    => $line1,
			'line_2'    => $line2,
			'game_name' => $game,
		);
	}

	/**
	 * Force Line 1 / Line 2 / game name into a brief (editor fields are source of truth).
	 *
	 * @param string $description
	 * @param string $line1
	 * @param string $line2
	 * @param string $game
	 * @return string
	 */
	public static function apply_thumb_facts_to_brief( $description, $line1 = '', $line2 = '', $game = '' ) {
		$description = (string) $description;
		$line1       = self::normalize_thumb_line( $line1 );
		$line2       = self::normalize_thumb_line( $line2 );
		$game        = trim( preg_replace( '/\s+/', ' ', TW_Validator::clean_text( (string) $game ) ) );
		$game        = preg_replace( '/\s+(transparent\s+png\s+)?logo$/i', '', $game );
		$game        = trim( (string) $game, " ." );

		if ( '' !== $line1 ) {
			if ( preg_match( '/Line 1:\s*[^\n]*/i', $description ) ) {
				$description = preg_replace( '/Line 1:\s*[^\n]*/i', 'Line 1: ' . $line1, $description, 1 );
			} else {
				$description = rtrim( $description ) . "\n\nLine 1: " . $line1;
			}
		}
		if ( '' !== $line2 ) {
			if ( preg_match( '/Line 2:\s*[^\n]*/i', $description ) ) {
				$description = preg_replace( '/Line 2:\s*[^\n]*/i', 'Line 2: ' . $line2, $description, 1 );
			} else {
				$description = rtrim( $description ) . "\n\nLine 2: " . $line2;
			}
		}
		if ( '' !== $game ) {
			if ( preg_match( '/authentic official\s+.+?\s+logo/i', $description ) ) {
				$description = preg_replace(
					'/authentic official\s+.+?\s+logo/i',
					'authentic official ' . $game . ' logo',
					$description,
					1
				);
			}
		}
		return $description;
	}

	/**
	 * @param string $text
	 * @return string
	 */
	public static function normalize_thumb_line( $text ) {
		$text = trim( (string) $text, " \t." );
		$text = preg_replace( '/\s+/', ' ', TW_Validator::clean_text( $text ) );
		$text = trim( (string) $text, " \t." );
		if ( '' === $text ) {
			return '';
		}
		if ( function_exists( 'mb_strtoupper' ) ) {
			return mb_strtoupper( $text, 'UTF-8' );
		}
		return strtoupper( $text );
	}

	/**
	 * Per-user remembered game names for autocomplete (newest first).
	 *
	 * @return array<int, string>
	 */
	public static function thumb_games() {
		$list = TW_Store::get( 'thumb_games', array() );
		if ( ! is_array( $list ) ) {
			return array();
		}
		$out = array();
		foreach ( $list as $name ) {
			$name = trim( (string) $name );
			if ( '' === $name ) {
				continue;
			}
			$out[] = $name;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Remember a game name for this user's autocomplete list.
	 *
	 * @param string $name
	 * @return array<int, string> Updated list.
	 */
	public static function remember_thumb_game( $name ) {
		$name = trim( preg_replace( '/\s+/', ' ', TW_Validator::clean_text( (string) $name ) ) );
		$name = preg_replace( '/\s+(transparent\s+png\s+)?logo$/i', '', $name );
		$name = trim( (string) $name, " ." );
		$list = self::thumb_games();
		if ( '' === $name ) {
			return $list;
		}
		$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
		$kept  = array( $name );
		foreach ( $list as $existing ) {
			$cmp = function_exists( 'mb_strtolower' ) ? mb_strtolower( $existing, 'UTF-8' ) : strtolower( $existing );
			if ( $cmp === $lower ) {
				continue;
			}
			$kept[] = $existing;
			if ( count( $kept ) >= 40 ) {
				break;
			}
		}
		TW_Store::set( 'thumb_games', $kept );
		return $kept;
	}

	/**
	 * Bake (or replace) the Headline Typography color/effect sentence in a brief.
	 *
	 * @param string $description
	 * @param array  $style       From resolve_thumb_style().
	 * @return string
	 */
	public static function apply_thumb_style_to_brief( $description, array $style ) {
		$description = (string) $description;
		$sentence    = trim( (string) ( $style['sentence'] ?? '' ) );
		if ( '' === $sentence ) {
			return $description;
		}
		// Match only the typography color sentence — never "Line 1 is larger than Line 2." above Line 1:/Line 2:.
		if ( preg_match( '/Line 1 fill is .+?Exact wording only — no paraphrase\./s', $description ) ) {
			$updated = preg_replace(
				'/Line 1 fill is .+?Exact wording only — no paraphrase\./s',
				$sentence,
				$description,
				1
			);
			return is_string( $updated ) ? $updated : $description;
		}
		if ( preg_match( '/Line 1 is white distressed heavy condensed lettering.+?Exact wording only — no paraphrase\./s', $description ) ) {
			$updated = preg_replace(
				'/Line 1 is white distressed heavy condensed lettering.+?Exact wording only — no paraphrase\./s',
				$sentence,
				$description,
				1
			);
			return is_string( $updated ) ? $updated : $description;
		}
		if ( preg_match( '/(Line 2:\s*[^\n]+)\s*$/s', $description ) ) {
			return rtrim( $description ) . "\n\n" . $sentence;
		}
		return rtrim( $description ) . "\n\nHeadline Typography:\n\n" . $sentence;
	}

	/**
	 * Write a thumbnail brief from title, description, transcript and optional screenshots.
	 *
	 * @param array  $input    Same shape as generate().
	 * @param array  $images   List of {mime: string, data: string} (base64, no data: prefix). May be empty.
	 * @param array  $pkg      Optional current draft package for title/body context.
	 * @param string $provider gemini or openai (same picker as Generate).
	 * @param array  $style    Optional headline style request (preset/effect/colors).
	 * @return array{description: string, thumb_style?: array}|WP_Error
	 */
	public static function describe_thumbnail( array $input, array $images, array $pkg = array(), $provider = 'gemini', array $style = array() ) {
		$images = self::normalize_images( $images );
		if ( is_wp_error( $images ) ) {
			return $images;
		}
		$resolved = self::resolve_thumb_style( $style );

		// Cap text context — full caption tracks are huge and not needed for a thumb brief.
		$input['transcript']          = mb_substr( trim( (string) ( $input['transcript'] ?? '' ) ), 0, 32000 );
		$input['current_description'] = mb_substr( trim( (string) ( $input['current_description'] ?? '' ) ), 0, 8000 );
		$input['notes']               = mb_substr( trim( (string) ( $input['notes'] ?? '' ) ), 0, 4000 );

		$title = trim( (string) ( $pkg['title'] ?? '' ) );
		$body  = trim( (string) ( $pkg['body'] ?? '' ) );
		$shot_count = count( $images );
		if ( $shot_count > 1 ) {
			$shots = 'Two inspiration screenshots are attached, in order. Image 1 is always the full-frame background photo. Image 2 is always the picture-in-picture photo. Never swap them. Never set inset to "No inset". Keep Image 1 wide — do not describe a zoomed crop that cuts off the sides. base_imagery must name the actual characters and moment visible in Image 1 so the render can preserve them (faces, outfits, poses), plus the combat focus and any energy/fire/plasma/atmosphere already present. inset describes Image 2 only. Do not invent a new foreground hero. If a large subject already reaches under the headline zone or toward the PiP, composition may note an opportunistic foreground overlap (subject in front of text/PiP) — do not force it; keep the hook readable. Inspect the lower left of Image 1. Keep a creator-avatar overlay only if one is already drawn there. If that corner is empty gameplay, composition must say channel logo only. Never invent a bald man, anime commander, or mascot. Exactly one game logo. Keep custom graphics ~100-150px inside every edge. Headline stays huge.';
		} elseif ( 1 === $shot_count ) {
			$shots = 'Only one screenshot is attached. It is the full-frame main background. Keep it wide — do not describe a zoomed crop that cuts off the sides. Set inset to "No inset". base_imagery must name the actual characters and moment visible in Image 1 so the render can preserve them, plus the combat focus and any energy/fire/plasma/atmosphere already present. Do not invent a new foreground hero. If a large subject already reaches under the headline zone, composition may note an opportunistic foreground overlap (subject in front of text) — do not force it; keep the hook readable. Inspect the lower left. Keep a creator-avatar overlay only if one is already drawn there. If that corner is empty gameplay, composition must say channel logo only. Never invent a bald man, anime commander, or mascot. Exactly one game logo. Keep custom graphics ~100-150px inside every edge. Headline stays huge.';
		} else {
			$shots = 'No screenshots are attached. Invent the full-bleed gameplay background from the draft title, description, transcript and timestamps. Set inset to "No inset". base_imagery must describe a vivid AAA-promotional scene that fits this video. When inventing a large foreground subject that naturally reaches the title zone, composition may allow an opportunistic overlap on the headline — do not force it; keep the hook readable. Lower left is channel logo only. Never invent an avatar. Exactly one game logo. Keep custom graphics ~100-150px inside every edge.';
		}
		$user  = "DRAFT TITLE: " . ( $title !== '' ? $title : ( $input['current_title'] ?: '(none)' ) ) . "\n\n"
			. "DRAFT DESCRIPTION BODY:\n" . ( $body !== '' ? mb_substr( $body, 0, 2500 ) : '(empty)' ) . "\n\n"
			. self::context( $input ) . "\n\n"
			. $shots . "\n\n"
			. 'Fill the six JSON fields for this video.';

		$system = TW_Settings::prompt_for_ai( 'thumb_prompt' ) . "\n" . self::THUMB_DESCRIBE_CONTRACT;
		if ( 'openai' === self::text_provider( $provider ) ) {
			$json = self::openai_chat( TW_Settings::get( 'openai_model' ), $system, $user, true, $images );
		} else {
			$parts = array_merge( array( array( 'text' => $user ) ), self::image_parts( $images ) );
			$json  = self::request(
				TW_Settings::get( 'model' ),
				$system,
				$parts,
				array(
					'responseMimeType' => 'application/json',
					'responseSchema'   => self::THUMB_DESCRIBE_SCHEMA,
					'temperature'      => 0.7,
				),
				true
			);
			if ( is_wp_error( $json ) ) {
				$json = self::openai_after_gemini( $json, $system, $user, true, $images );
			}
		}
		if ( is_wp_error( $json ) ) {
			return $json;
		}
		$desc = self::format_thumb_concept( $json, $shot_count, $resolved );
		if ( is_wp_error( $desc ) ) {
			return $desc;
		}
		$facts = self::parse_thumb_brief_facts( $desc );
		return array(
			'description' => $desc,
			'thumb_style' => $resolved,
			'line_1'      => $facts['line_1'],
			'line_2'      => $facts['line_2'],
			'game_name'   => $facts['game_name'],
		);
	}

	/**
	 * Print the description box in the fixed channel concept shape.
	 * The model only supplies the per-video facts.
	 *
	 * @param array $json       Decoded model object.
	 * @param int   $shot_count Attached screenshot count.
	 * @param array $style      Resolved headline style from resolve_thumb_style().
	 * @return string|WP_Error
	 */
	private static function format_thumb_concept( array $json, $shot_count = 1, array $style = array() ) {
		$composition = self::thumb_prose( $json, 'composition', '/^composition style:\s*/i' );
		$base        = self::thumb_prose( $json, 'base_imagery', '/^base imagery\s*\(image 1\):\s*/i' );
		$inset       = self::thumb_prose( $json, 'inset', '/^tactical inset\s*\(image 2\):\s*/i' );
		$game        = self::thumb_prose( $json, 'game_name', '/^(the\s+authentic\s+official\s+|authentic\s+official\s+)/i' );
		$line1       = self::thumb_line( $json, 'line_1' );
		$line2       = self::thumb_line( $json, 'line_2' );
		$shot_count  = (int) $shot_count;
		$id          = TW_Settings::identity();
		$logo_brief  = $id['channel_logo_brief'] !== ''
			? $id['channel_logo_brief']
			: 'Use the channel logo mark for this creator.';

		$game = preg_replace( '/\s+(transparent\s+png\s+)?logo$/i', '', $game );
		$game = trim( (string) $game, " ." );

		if ( '' === $composition || '' === $base || '' === $inset || '' === $game || '' === $line1 || '' === $line2 ) {
			return new WP_Error( 'tw_ai', 'The thumbnail concept came back incomplete. Try Write thumbnail description again.' );
		}

		if ( $shot_count > 1 && preg_match( '/^no inset\b/i', $inset ) ) {
			$inset = 'the second attached screenshot';
		}

		if ( preg_match( '/^no inset\b/i', $inset ) ) {
			$inset = 'No inset. The game logo can sit in the top right.';
		} else {
			if ( false === stripos( $inset, 'Positioned in the upper right' ) ) {
				$subject = $inset;
				if ( 0 === stripos( $subject, 'showcasing ' ) ) {
					$subject = substr( $subject, strlen( 'showcasing ' ) );
				}
				$inset = 'Positioned in the upper right as a small action card, showcasing ' . $subject;
			}
			if ( false === stripos( $inset, 'thin' ) || false === stripos( $inset, 'border' ) ) {
				$inset = rtrim( $inset, " ." ) . '. Thin 3-6px accent border (steel or cyan) with a soft drop shadow. No thick gold frame. Keep it at least 150px from the top and right edges, and small enough that every letter of the headline stays fully on the canvas.';
			}
			if ( $shot_count > 1 && false === stripos( $inset, 'Image 2' ) ) {
				$inset = rtrim( $inset, " ." ) . '. This card is Image 2 only. Never use Image 2 as the main background.';
			}
		}

		if ( $shot_count > 1 ) {
			$roles   = "MODE A — CINEMATIC SCREENSHOT ENHANCEMENT. Image 1 is the full-frame background photo. Image 2 is only the picture-in-picture card. Never swap them. Keep Image 1's left and right sides visible — do not zoom-crop the background.\n\n";
			$subject = "Cinematically enhance Image 1 as the main background to AAA promotional quality. Keep every character in that shot: same faces, skin, hair, bodies, clothes, gear, poses, camera, weapons, environment. Relight, grade, and punch up existing combat effects aggressively — do not leave a flat raw capture. Do not replace anyone with a lookalike. Do not invent a new foreground hero or a different battle.\n\n";
			$lower   = "Inspect the lower-left of Image 1. If an illustrated creator avatar is already drawn there, keep that exact face, outfit, colors, mascot, and pose. If that corner is empty gameplay, channel logo ONLY. Never invent a bald cartoon man, anime commander, cat, mascot, or armored portrait from memory.\n\n";
		} elseif ( 1 === $shot_count ) {
			$roles   = "MODE A — CINEMATIC SCREENSHOT ENHANCEMENT. Only Image 1 is attached. It is the full-frame main background. No picture-in-picture. Keep its left and right sides visible — do not zoom-crop.\n\n";
			$subject = "Cinematically enhance Image 1 as the main background to AAA promotional quality. Keep every character in that shot: same faces, skin, hair, bodies, clothes, gear, poses, camera, weapons, environment. Relight, grade, and punch up existing combat effects aggressively — do not leave a flat raw capture. Do not replace anyone with a lookalike. Do not invent a new foreground hero or a different battle.\n\n";
			$lower   = "Inspect the lower-left of Image 1. If an illustrated creator avatar is already drawn there, keep that exact face, outfit, colors, mascot, and pose. If that corner is empty gameplay, channel logo ONLY. Never invent a bald cartoon man, anime commander, cat, mascot, or armored portrait from memory.\n\n";
		} else {
			$roles   = "MODE B — GENERATED SCENE. No screenshots are attached. Paint the full-bleed main background from the Base Imagery below. No picture-in-picture.\n\n";
			$subject = "Invent the main background from Base Imagery as AAA promotional key art. Match the game and moment in the brief.\n\n";
			$lower   = "Lower left is channel logo only. Do not invent a face, anime figure, cat, or mascot.\n\n";
		}

		return "7. Custom 16:9 Thumbnail Concept\n"
			. "Canvas: 1920x1080. Exact 16:9 widescreen. No black bars. When a screenshot is attached, cinematically enhance it to AAA promotional quality and keep every character recognizable. SAFE ZONE: custom graphics stay ~100-150px from every edge (prefer ~150px for the headline). Leave breathing room on the left and right. Never crop a word. Flush edges are a failed thumbnail. About three dominant elements. Headline stays huge — never shrink it to fix crowding.\n"
			. "\n"
			. $roles
			. 'Composition Style: ' . $composition . "\n"
			. "\n"
			. 'Base Imagery (Image 1): ' . $base . "\n"
			. "\n"
			. "Main Subject:\n"
			. "\n"
			. $subject
			. 'Tactical Inset (Image 2): ' . $inset . "\n"
			. "\n"
			. "Lower-Left Character:\n"
			. "\n"
			. $lower
			. 'Channel branding: ' . $logo_brief . " Prefer the attached channel logo file when present. At least 100-150px in from the left and bottom. Do not invent an avatar unless one is already drawn in Image 1.\n"
			. "\n"
			. "Official Game Logo (exactly one):\n"
			. "\n"
			. 'Place exactly one authentic official ' . $game . " logo when a logo file is not being pasted by the app afterward. Never two copies. Top right when there is no inset; bottom right when there is an inset, raised above the duration badge. Keep it 100-150px from the edges and smaller than the headline.\n"
			. "\n"
			. "Headline Typography:\n"
			. "\n"
			. "Line 1 is larger than Line 2. Both lines are huge and mobile-readable (~25-40% of canvas width). Sit in open negative space (default upper-left if clear), about 100-150px in from the edges. A natural foreground subject may clip the bottom of the letters or a PiP corner for depth when the shot already reaches there — keep the words readable or easy to infer; do not bury logos or faces. No letter is cut off by the canvas edge. Do not shrink these lines to make room — shrink the PiP or logo instead. A slight dynamic tilt is fine.\n"
			. "\n"
			. 'Line 1: ' . $line1 . "\n"
			. "\n"
			. 'Line 2: ' . $line2 . "\n"
			. "\n"
			. ( ! empty( $style['sentence'] )
				? $style['sentence']
				: self::resolve_thumb_style()['sentence'] );
	}

	/** One prose field, labels and extra whitespace removed. */
	private static function thumb_prose( array $json, $key, $label_pattern ) {
		$text = TW_Validator::clean_text( trim( (string) ( $json[ $key ] ?? '' ) ) );
		$text = preg_replace( '/\s+/', ' ', $text );
		$text = preg_replace( $label_pattern, '', (string) $text );
		return trim( (string) $text );
	}

	/** A headline line: words only, forced to caps. */
	private static function thumb_line( array $json, $key ) {
		$text = self::thumb_prose( $json, $key, '/^line\s*[12]\s*:\s*/i' );
		$text = trim( $text, " \t." );
		if ( function_exists( 'mb_strtoupper' ) ) {
			$text = mb_strtoupper( $text, 'UTF-8' );
		} else {
			$text = strtoupper( $text );
		}
		return trim( $text );
	}

	/**
	 * Clamp cinematic enhancement intensity to 1–5 (default Level 4 — AAA Promotional).
	 *
	 * @param mixed $level
	 * @return int
	 */
	public static function normalize_enhance_intensity( $level ) {
		$level = (int) $level;
		if ( $level < 1 || $level > 5 ) {
			$level = (int) TW_Settings::get( 'thumb_enhance_intensity' );
		}
		if ( $level < 1 || $level > 5 ) {
			$level = 4;
		}
		return $level;
	}

	/**
	 * Per-request intensity block for the image model. Levels are illustrative focus,
	 * not measured slider values.
	 *
	 * @param int $level 1–5
	 * @return string
	 */
	public static function enhance_intensity_block( $level ) {
		$level = self::normalize_enhance_intensity( $level );
		$labels = array(
			1 => 'Natural — basic exposure correction and mild contrast only.',
			2 => 'Enhanced — noticeable saturation, clarity, and localized lighting.',
			3 => 'Cinematic — strong color grading, subject separation, energy effects, directional light.',
			4 => 'AAA Promotional — aggressive cinematic relighting, rich selective color, metallic texture punch, dramatic atmosphere, premium depth. Default for Gregatron Games-style thumbs.',
			5 => 'Maximum Thumbnail Punch — highly stylized promotional treatment: intense but controlled colors, strong subject lighting, dramatic contrast, maximum mobile readability. Prefer for boss fights, explosions, desperate survival, major achievements.',
		);
		$focus = array(
			1 => 'Subject lighting ~40%. Color separation ~30%. Global saturation ~10%. Background blur ~0%.',
			2 => 'Subject lighting ~60%. Color separation ~50%. Selective vibrancy ~45%. Texture clarity ~40%. Global saturation ~15%.',
			3 => 'Subject lighting ~75%. Color separation ~70%. Cinematic contrast ~70%. Selective vibrancy ~65%. Combat effects ~60%. Texture ~55%. Atmosphere ~45%. Global saturation ~20%. Background blur ~5%.',
			4 => 'Subject lighting ~90%. Color separation ~85%. Cinematic contrast ~85%. Selective vibrancy ~80%. Combat effect enhancement ~75%. Texture clarity ~70%. Atmospheric enhancement ~60%. Global saturation ~30% (keep selective higher). Background blur ~10% — prefer lighting/atmosphere depth over mushy blur.',
			5 => 'Push every Level-4 target harder while staying controlled: richer selective color, hotter subject light, stronger effect bloom, clearer foreground texture. Still preserve characters, camera, and story. Still avoid neon radioactive filters and crushed-black mush.',
		);
		return "ENHANCEMENT INTENSITY — Level {$level}/5: {$labels[ $level ]}\n"
			. "Creative focus (illustrative, not measured settings): {$focus[ $level ]}\n"
			. "Starting-point ranges (adapt to histogram/scene; do not max every knob blindly): "
			. "global exposure 0 to +0.30 EV; primary subject +0.20 to +0.65 EV; contrast +15% to +30%; "
			. "global sat +5% to +15%; selective subject sat +15% to +35%; vibrance +20% to +40%; "
			. "local clarity +15% to +30%; texture +10% to +25%; background sat 0% to -15% when needed; "
			. "subtle vignette ~5% to 12%; adaptive edge-aware sharpen. Prevent clipping, crushed shadows, unnatural neon, and excessive glow.\n"
			. 'Apply cinematic enhancement to gameplay (and PiP) before typography and branding. Do not grade the headline, channel logo, or game logo.';
	}

	/**
	 * Create a 16:9 thumbnail image from the approved brief and optional screenshots.
	 * Editor Gemini/ChatGPT picker chooses the image family when $provider is set;
	 * otherwise Settings > image provider is used.
	 *
	 * @param string $description Approved brief.
	 * @param array  $images      List of {mime, data}. May be empty.
	 * @param array  $logos      Corner logo files for post-compose.
	 * @param string $provider   Optional editor text provider (openai|gemini).
	 * @param array  $style      Optional headline style request; rewrites brief typography when set.
	 * @param int    $intensity  Cinematic enhancement level 1–5 (0 = site default).
	 * @return array{mime: string, data: string}|WP_Error
	 */
	public static function generate_thumbnail( $description, array $images, array $logos = array(), $provider = '', array $style = array(), $intensity = 0 ) {
		$description = trim( (string) $description );
		if ( '' === $description ) {
			return new WP_Error( 'tw_ai', 'Approve or write a thumbnail description first.' );
		}
		$images = self::normalize_images( $images );
		if ( is_wp_error( $images ) ) {
			return $images;
		}
		// Only rewrite typography on Create when the editor locked a look.
		// Random + empty colors leaves the brief's already-baked sentence alone.
		if ( self::thumb_style_request_is_explicit( $style ) ) {
			$description = self::apply_thumb_style_to_brief( $description, self::resolve_thumb_style( $style ) );
		}

		// Screenshots only go to the image model. Corner logos are pasted in code
		// afterward at fixed safe insets so we never get a doubled "photo frame".
		$prompt   = self::render_prompt( $description, count( $images ), $logos, $intensity );
		$family   = '' !== trim( (string) $provider )
			? self::text_provider( $provider )
			: TW_Settings::get( 'image_provider' );
		if ( 'openai' === $family ) {
			$image = $images ? self::openai_edit( $prompt, $images ) : self::openai_generate( $prompt );
		} else {
			$image = self::gemini_image( $prompt, $images );
		}
		if ( is_wp_error( $image ) ) {
			return $image;
		}
		$fitted = self::fit_16x9( $image['data'] );
		if ( is_string( $fitted ) && '' !== $fitted ) {
			$with_logos = self::composite_corner_logos( $fitted, $logos );
			$image['data'] = ( is_string( $with_logos ) && '' !== $with_logos ) ? $with_logos : $fitted;
			$image['mime'] = 'image/png';
		}
		return $image;
	}

	/**
	 * Paste attached channel/game logo PNGs onto the finished 16:9 card at a fixed
	 * ~150px inset. Background stays one continuous full-bleed image.
	 *
	 * @param string $b64   Fitted thumbnail, raw base64.
	 * @param array  $logos List of {data, mime, pos, label}.
	 * @return string Base64 PNG, or the original string when GD cannot run.
	 */
	private static function composite_corner_logos( $b64, array $logos ) {
		if ( ! $logos || ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'imagepng' ) ) {
			return $b64;
		}
		$bin = base64_decode( (string) $b64, true );
		if ( false === $bin || '' === $bin ) {
			return $b64;
		}
		$dst = imagecreatefromstring( $bin );
		if ( ! $dst ) {
			return $b64;
		}
		imagealphablending( $dst, true );
		imagesavealpha( $dst, true );

		$out_w  = imagesx( $dst );
		$out_h  = imagesy( $dst );
		$margin = 150;
		$placed = false;

		foreach ( $logos as $logo ) {
			if ( empty( $logo['data'] ) ) {
				continue;
			}
			$pos = strtolower( trim( (string) ( $logo['pos'] ?? '' ) ) );
			if ( '' === $pos || 'none' === $pos ) {
				continue;
			}
			$logo_bin = base64_decode( (string) $logo['data'], true );
			if ( false === $logo_bin || '' === $logo_bin ) {
				continue;
			}
			$src = imagecreatefromstring( $logo_bin );
			if ( ! $src ) {
				continue;
			}
			$sw = imagesx( $src );
			$sh = imagesy( $src );
			if ( $sw < 2 || $sh < 2 ) {
				imagedestroy( $src );
				continue;
			}

			$is_game = ( false !== stripos( (string) ( $logo['label'] ?? '' ), 'game' ) );
			$max_w   = $is_game ? 320 : 260;
			$max_h   = $is_game ? 180 : 160;
			$scale   = min( $max_w / $sw, $max_h / $sh, 1 );
			$dw      = max( 1, (int) round( $sw * $scale ) );
			$dh      = max( 1, (int) round( $sh * $scale ) );

			if ( false !== strpos( $pos, 'right' ) ) {
				$x = $out_w - $margin - $dw;
			} else {
				$x = $margin;
			}
			if ( false !== strpos( $pos, 'lower' ) || false !== strpos( $pos, 'bottom' ) ) {
				$y = $out_h - $margin - $dh;
			} else {
				$y = $margin;
			}
			$x = max( 0, min( $x, $out_w - $dw ) );
			$y = max( 0, min( $y, $out_h - $dh ) );

			$resized = imagecreatetruecolor( $dw, $dh );
			if ( ! $resized ) {
				imagedestroy( $src );
				continue;
			}
			imagealphablending( $resized, false );
			imagesavealpha( $resized, true );
			$clear = imagecolorallocatealpha( $resized, 0, 0, 0, 127 );
			imagefilledrectangle( $resized, 0, 0, $dw, $dh, $clear );
			imagealphablending( $resized, true );
			imagecopyresampled( $resized, $src, 0, 0, 0, 0, $dw, $dh, $sw, $sh );
			imagecopy( $dst, $resized, $x, $y, 0, 0, $dw, $dh );
			imagedestroy( $resized );
			imagedestroy( $src );
			$placed = true;
		}

		if ( ! $placed ) {
			imagedestroy( $dst );
			return $b64;
		}

		ob_start();
		imagepng( $dst );
		$out = ob_get_clean();
		imagedestroy( $dst );
		if ( ! is_string( $out ) || '' === $out ) {
			return $b64;
		}
		return base64_encode( $out );
	}

	/**
	 * Force a generated thumbnail to 1920x1080. A near-16:9 frame is scaled.
	 * A taller 3:2 frame (legacy OpenAI size) is center-cropped on the top and
	 * bottom only — width is kept so left/right safe margins survive. Square or
	 * wider frames crop the excess axis. No letterbox matte.
	 *
	 * @param string $b64 Raw base64, no data: prefix.
	 * @return string Base64 PNG, or the original string when GD cannot run.
	 */
	private static function fit_16x9( $b64 ) {
		if ( ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'imagepng' ) ) {
			return $b64;
		}
		$bin = base64_decode( (string) $b64, true );
		if ( false === $bin || '' === $bin ) {
			return $b64;
		}
		$src = imagecreatefromstring( $bin );
		if ( ! $src ) {
			return $b64;
		}
		$w = imagesx( $src );
		$h = imagesy( $src );
		if ( $w < 2 || $h < 2 ) {
			imagedestroy( $src );
			return $b64;
		}

		$target = 16 / 9;
		$ratio  = $w / $h;
		$crop_x = 0;
		$crop_y = 0;
		$crop_w = $w;
		$crop_h = $h;
		if ( $ratio > $target * 1.01 ) {
			$crop_w = (int) round( $h * $target );
			$crop_x = (int) floor( ( $w - $crop_w ) / 2 );
		} elseif ( $ratio < $target * 0.99 ) {
			$crop_h = (int) round( $w / $target );
			$crop_y = (int) floor( ( $h - $crop_h ) / 2 );
		}

		$dst = imagecreatetruecolor( 1920, 1080 );
		if ( ! $dst ) {
			imagedestroy( $src );
			return $b64;
		}
		imagecopyresampled( $dst, $src, 0, 0, $crop_x, $crop_y, 1920, 1080, $crop_w, $crop_h );
		ob_start();
		imagepng( $dst );
		$out = ob_get_clean();
		imagedestroy( $src );
		imagedestroy( $dst );
		if ( ! is_string( $out ) || '' === $out ) {
			return $b64;
		}
		return base64_encode( $out );
	}

	/**
	 * Landscape size this OpenAI image model will accept.
	 * Legacy chatgpt-image-latest / gpt-image-1 only allow 1536x1024 (3:2).
	 * gpt-image-2 and newer accept true 16:9 (both sides divisible by 16).
	 * 1920x1080 is rejected because 1080 is not divisible by 16, so we ask for
	 * 1536x864 and scale up to 1920x1080.
	 *
	 * @param string $model
	 * @return string
	 */
	private static function openai_image_size( $model ) {
		$model = strtolower( (string) $model );
		$fixed = array( 'chatgpt-image-latest', 'gpt-image-1', 'gpt-image-1.5', 'gpt-image-1-mini', 'dall-e-2', 'dall-e-3' );
		foreach ( $fixed as $name ) {
			if ( $model === $name || 0 === strpos( $model, $name . '-' ) ) {
				return '1536x1024';
			}
		}
		return '1536x864';
	}

	/**
	 * Standing render instructions + the approved per-video brief.
	 *
	 * @param string $description
	 * @param int    $shot_count
	 * @param array  $logos
	 * @param int    $intensity 0 = site default.
	 * @return string
	 */
	private static function render_prompt( $description, $shot_count, array $logos = array(), $intensity = 0 ) {
		$standing   = trim( (string) TW_Settings::prompt_for_ai( 'thumb_render_prompt' ) );
		$shot_count = (int) $shot_count;
		$logo_block = self::logo_block( $shot_count, $logos );
		$has_logos  = ( '' !== $logo_block );
		$intensity  = self::normalize_enhance_intensity( $intensity );

		if ( $shot_count > 1 ) {
			$shots = 'MODE A. Two reference screenshots are attached as shot1.png then shot2.png. Cinematically enhance BOTH shots to AAA promotional quality — the finished card must still be those photos, not a redesign. Keep every character from shot1 (faces, outfits, poses, silhouettes); do not replace them with lookalikes. Relight, selectively grade, and punch up existing combat/atmosphere before adding type. shot1/Image 1 = ONE full-frame background (keep left and right sides; do not zoom-crop). shot2/Image 2 = distinct PiP card (~20-30% width) with the same enhancement pass, thin 2-6px accent border, usually upper-right. Never swap them. Never blend Image 2 into the background. When a large subject in shot1 already reaches the headline or PiP, let it overlap those overlays for depth if it stays readable — do not force it. Do not invent a hero or avatar. Headline stays huge, ~100-150px in.';
		} elseif ( 1 === $shot_count ) {
			$shots = 'MODE A. One reference screenshot is attached as shot1.png. Cinematically enhance it to AAA promotional quality while keeping it recognizable as that shot. Keep every character (faces, outfits, poses); do not replace them with lookalikes. Relight, selectively grade, and punch up existing combat/atmosphere before adding type. It is ONE full-frame background (keep left and right sides; do not zoom-crop). No picture-in-picture. When a large subject already reaches the headline, let it clip the letters for depth if they stay readable — do not force it. Do not invent a hero or avatar. Headline stays huge, ~100-150px in.';
		} else {
			$shots = 'MODE B. No screenshots are attached. Invent ONE full-bleed gameplay background from the brief as AAA promotional key art. No picture-in-picture. Opportunistic foreground overlap on the headline is fine when the subject naturally reaches it and the words stay readable. Headline stays huge, ~100-150px in. Do not invent an avatar.';
		}
		if ( $has_logos ) {
			$shots .= ' Do not paint channel/game logos — the app pastes those later. Leave those corners empty.';
		} else {
			$shots .= ' Paint the channel logo lower-left and one official game logo (upper-right, or lower-right if there is an inset), each ~100-150px from the edges and smaller than the headline.';
		}

		$size = self::openai_image_size( TW_Settings::get( 'openai_image_model' ) );
		$frame = ( '1536x1024' === $size )
			? 'Paint on a 1536x1024 canvas. The top and bottom are then trimmed and the picture is saved at 1920x1080, which is 16:9. Keep every graphic at least 180px inside this taller canvas so the trim still leaves ~100-150px padding on the final 16:9 frame. Leave empty gameplay on the left and right.'
			: 'Paint on a ' . $size . ' canvas. That is exact 16:9. It is saved at 1920x1080. Keep every graphic ~100-150px from every edge. Prefer about 150px for the headline. Leave empty gameplay breathing room on the left and right.';
		$edge_safe = $has_logos
			? '[FINAL CHECK] Gameplay looks expensive and dimensional, not a flat raw screenshot. Screenshot characters preserved. One continuous background to the rim. No doubled photo frame. No zoom-cropped sides. Huge headline. Custom graphics ~100-150px inset. Natural subject-over-text/PiP overlap only when earned and still readable. Do not paint corner logos — leave those corners empty for the app. Readable at mobile size.'
			: '[FINAL CHECK] Gameplay looks expensive and dimensional, not a flat raw screenshot. Screenshot characters preserved. One continuous background to the rim. No doubled photo frame. No zoom-cropped sides. Huge headline. Channel logo, game logo, and inset ~100-150px inset. Exactly one of each logo. Natural subject-over-text/PiP overlap only when earned and still readable. Readable at mobile size.';
		return $standing . "\n\n"
			. self::enhance_intensity_block( $intensity ) . "\n\n"
			. $frame . " Keep every letter inside the canvas. Do not crop a letter at the frame edge. A subject may overlap letters for depth when appropriate.\n\n"
			. $shots . "\n\n"
			. "APPROVED THUMBNAIL BRIEF:\n" . trim( (string) $description )
			. ( $has_logos ? "\n\n" . $logo_block : '' )
			. "\n\n" . $edge_safe;
	}

	/**
	 * Tell the image model to leave corner logo boxes empty. UploadWriter pastes
	 * the real PNG files afterward at a fixed 120px inset.
	 *
	 * @param int   $shot_count
	 * @param array $logos
	 * @return string
	 */
	private static function logo_block( $shot_count, array $logos ) {
		$corners = array();
		foreach ( $logos as $logo ) {
			if ( empty( $logo['data'] ) ) {
				continue;
			}
			$pos = strtolower( trim( (string) ( $logo['pos'] ?? '' ) ) );
			if ( '' === $pos || 'none' === $pos ) {
				continue;
			}
			$label = trim( (string) ( $logo['label'] ?? 'logo' ) );
			$corners[] = $label . ' will be pasted later in the ' . $pos . ' corner';
		}
		if ( ! $corners ) {
			return '';
		}
		return "CORNER LOGOS (app will paste these after you finish — do not paint them)\n"
			. implode( "\n", $corners ) . "\n"
			. "Leave those corners empty of logos and wordmarks. Do not invent a channel logo, game logo, or duplicate badge. Keep the headline and any inset at least 150px from every edge so they do not collide with the pasted logos.";
	}

	/** Gemini native image generation with reference screenshots. */
	private static function gemini_image( $prompt, array $images ) {
		$parts = array_merge( array( array( 'text' => $prompt ) ), self::image_parts( $images ) );
		return self::request(
			TW_Settings::get( 'image_model' ),
			null,
			$parts,
			array(
				'responseModalities' => array( 'TEXT', 'IMAGE' ),
				'imageConfig'        => array( 'aspectRatio' => '16:9' ),
			),
			'image'
		);
	}

	/**
	 * OpenAI Images generations endpoint when no reference screenshots or logos are attached.
	 *
	 * @return array{mime: string, data: string}|WP_Error
	 */
	private static function openai_generate( $prompt ) {
		$key = TW_Settings::get( 'openai_key' );
		if ( ! $key ) {
			return new WP_Error( 'tw_ai', 'Add your OpenAI API key in TubeWriter > Settings, or switch the image provider to Gemini.' );
		}

		$model = TW_Settings::get( 'openai_image_model' );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		$response = wp_remote_post(
			'https://api.openai.com/v1/images/generations',
			array(
				'timeout' => 150,
				'headers' => array(
					'Authorization' => 'Bearer ' . $key,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'model'           => $model,
						'prompt'          => $prompt,
						'size'            => self::openai_image_size( $model ),
						'quality'         => TW_Settings::get( 'openai_image_quality' ),
						'output_format'   => 'png',
						'n'               => 1,
					)
				),
			)
		);

		return self::openai_image_response( $response, $model );
	}

	/**
	 * OpenAI Images edits endpoint with reference screenshots (ChatGPT-style image).
	 *
	 * @return array{mime: string, data: string}|WP_Error
	 */
	private static function openai_edit( $prompt, array $images ) {
		$key = TW_Settings::get( 'openai_key' );
		if ( ! $key ) {
			return new WP_Error( 'tw_ai', 'Add your OpenAI API key in TubeWriter > Settings, or switch the image provider to Gemini.' );
		}

		$model   = TW_Settings::get( 'openai_image_model' );
		$quality = TW_Settings::get( 'openai_image_quality' );
		$boundary = 'tw' . wp_generate_password( 24, false, false );
		$body     = '';

		$fields = array(
			'model'         => $model,
			'prompt'        => $prompt,
			'size'          => self::openai_image_size( $model ),
			'quality'       => $quality,
			'output_format' => 'png',
		);
		// gpt-image-1.x honors input_fidelity; gpt-image-2+ always uses high fidelity.
		$model_l = strtolower( (string) $model );
		if (
			false !== strpos( $model_l, 'gpt-image-1' )
			|| 'chatgpt-image-latest' === $model_l
		) {
			$fields['input_fidelity'] = 'high';
		}
		foreach ( $fields as $name => $value ) {
			$body .= '--' . $boundary . "\r\n";
			$body .= 'Content-Disposition: form-data; name="' . $name . "\"\r\n\r\n";
			$body .= $value . "\r\n";
		}

		$i = 0;
		foreach ( $images as $img ) {
			$i++;
			$bin  = base64_decode( $img['data'], true );
			$mime = $img['mime'];
			$ext  = ( false !== strpos( $mime, 'jpeg' ) || false !== strpos( $mime, 'jpg' ) ) ? 'jpg' : ( false !== strpos( $mime, 'webp' ) ? 'webp' : 'png' );
			if ( false === $bin ) {
				return new WP_Error( 'tw_ai', 'Could not decode a pasted screenshot.' );
			}
			$body .= '--' . $boundary . "\r\n";
			$body .= 'Content-Disposition: form-data; name="image[]"; filename="shot' . $i . '.' . $ext . "\"\r\n";
			$body .= 'Content-Type: ' . $mime . "\r\n\r\n";
			$body .= $bin . "\r\n";
		}
		$body .= '--' . $boundary . "--\r\n";

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		$response = wp_remote_post(
			'https://api.openai.com/v1/images/edits',
			array(
				'timeout' => 150,
				'headers' => array(
					'Authorization' => 'Bearer ' . $key,
					'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
				),
				'body'    => $body,
			)
		);

		return self::openai_image_response( $response, $model );
	}

	/**
	 * Shared OpenAI image response parsing for generations and edits.
	 *
	 * @param array|WP_Error $response
	 * @param string         $model
	 * @return array{mime: string, data: string}|WP_Error
	 */
	private static function openai_image_response( $response, $model ) {
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'tw_ai', 'Could not reach OpenAI: ' . $response->get_error_message() );
		}

		$code = wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code >= 400 ) {
			$msg = $data['error']['message'] ?? ( 'HTTP ' . $code );
			if ( 401 === $code || 403 === $code ) {
				$msg = 'OpenAI rejected the API key. Check it in Settings. ' . $msg;
			} elseif ( 429 === $code ) {
				$msg = 'OpenAI rate limit or quota hit. Wait and try again. ' . $msg;
			} elseif ( 404 === $code ) {
				$msg = 'OpenAI image model "' . $model . '" not found. Try gpt-image-2.5-sunburst or gpt-image-2.5-flare in Settings. ' . $msg;
			}
			return new WP_Error( 'tw_ai', wp_strip_all_tags( $msg ) );
		}

		$b64 = $data['data'][0]['b64_json'] ?? '';
		if ( '' === $b64 ) {
			$url = $data['data'][0]['url'] ?? '';
			if ( $url && self::openai_image_url_allowed( $url ) ) {
				$fetched = wp_safe_remote_get( $url, array( 'timeout' => 60 ) );
				if ( ! is_wp_error( $fetched ) && 200 === wp_remote_retrieve_response_code( $fetched ) ) {
					$bin = wp_remote_retrieve_body( $fetched );
					if ( $bin ) {
						return array(
							'mime' => 'image/png',
							'data' => base64_encode( $bin ),
						);
					}
				}
			}
			return new WP_Error( 'tw_ai', 'OpenAI returned no image. Try again or switch quality/model in Settings.' );
		}

		return array(
			'mime' => 'image/png',
			'data' => $b64,
		);
	}

	/** Only https hosts ending in openai.com or oaiusercontent.com. */
	private static function openai_image_url_allowed( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( empty( $parts['scheme'] ) || 'https' !== strtolower( (string) $parts['scheme'] ) ) {
			return false;
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( '' === $host ) {
			return false;
		}
		return (bool) preg_match( '/(^|\.)openai\.com$|(^|\.)oaiusercontent\.com$/', $host );
	}

	/**
	 * ChatGPT text completion. Returns package text, decoded JSON when $raw, or WP_Error.
	 *
	 * @param string $model
	 * @param string $system
	 * @param string $user_text
	 * @param bool   $raw
	 * @param array  $images Optional screenshots as {mime, data} for vision (thumbnail briefs).
	 * @return mixed|WP_Error
	 */
	private static function openai_chat( $model, $system, $user_text, $raw, array $images = array() ) {
		self::$last_usage = null;
		$key = TW_Settings::get( 'openai_key' );
		if ( ! $key ) {
			$where = TW_Context::is_user() ? 'your account settings' : 'TubeWriter > Settings';
			return new WP_Error( 'tw_ai', 'ChatGPT needs an OpenAI API key. Add it in ' . $where . ', then pick ChatGPT again.' );
		}
		$model = trim( (string) $model );
		if ( '' === $model ) {
			$model = TW_DEFAULT_OPENAI_MODEL;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		$user_content = (string) $user_text;
		if ( $images ) {
			$parts = array(
				array(
					'type' => 'text',
					'text' => (string) $user_text,
				),
			);
			foreach ( $images as $img ) {
				$parts[] = array(
					'type'      => 'image_url',
					'image_url' => array(
						'url' => 'data:' . $img['mime'] . ';base64,' . $img['data'],
					),
				);
			}
			$user_content = $parts;
		}

		$response = wp_remote_post(
			'https://api.openai.com/v1/chat/completions',
			array(
				'timeout' => 150,
				'headers' => array(
					'Authorization' => 'Bearer ' . $key,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'model'           => $model,
						'temperature'     => 0.9,
						'response_format' => array( 'type' => 'json_object' ),
						'messages'        => array(
							array( 'role' => 'system', 'content' => (string) $system ),
							array( 'role' => 'user', 'content' => $user_content ),
						),
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			$err = $response->get_error_message();
			if ( false !== stripos( $err, 'timed out' ) || false !== stripos( $err, 'cURL error 28' ) ) {
				return new WP_Error( 'tw_ai', 'ChatGPT did not answer (the request timed out). Nothing was changed. Try Gemini, or try again in a minute.' );
			}
			return new WP_Error( 'tw_ai', 'Could not reach ChatGPT: ' . $err . ' Nothing was changed.' );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code >= 400 ) {
			$raw_msg = is_array( $data ) ? ( $data['error']['message'] ?? ( 'HTTP ' . $code ) ) : ( 'HTTP ' . $code );
			if ( 401 === $code || 403 === $code ) {
				$msg = 'ChatGPT rejected the API key. Check the OpenAI key in Settings. ' . $raw_msg;
			} elseif ( 404 === $code || false !== stripos( $raw_msg, 'does not exist' ) || false !== stripos( $raw_msg, 'not found' ) ) {
				$msg = 'ChatGPT model "' . $model . '" was not found. Change the OpenAI text model in Settings. ' . $raw_msg;
			} elseif ( 429 === $code ) {
				$msg = 'ChatGPT rate limit or quota hit. Nothing was changed. Wait a minute and try again. ' . $raw_msg;
			} else {
				$msg = 'ChatGPT: ' . $raw_msg;
			}
			return new WP_Error( 'tw_ai', wp_strip_all_tags( $msg ) );
		}

		if ( ! empty( $data['usage'] ) && is_array( $data['usage'] ) ) {
			self::remember_usage(
				array(
					'provider'     => 'openai',
					'model'        => $model,
					'prompt'       => (int) ( $data['usage']['prompt_tokens'] ?? 0 ),
					'completion'   => (int) ( $data['usage']['completion_tokens'] ?? 0 ),
					'total'        => (int) ( $data['usage']['total_tokens'] ?? 0 ),
					'reused_cache' => (int) ( $data['usage']['prompt_tokens_details']['cached_tokens'] ?? 0 ),
				)
			);
		}

		$text = (string) ( $data['choices'][0]['message']['content'] ?? '' );
		if ( '' === trim( $text ) ) {
			return new WP_Error( 'tw_ai', 'ChatGPT returned nothing. Nothing was changed. Try again.' );
		}
		if ( $raw ) {
			$json = json_decode( trim( $text ), true );
			return is_array( $json ) ? $json : new WP_Error( 'tw_ai', 'ChatGPT answer was not valid JSON. Try again.' );
		}
		return $text;
	}

	/**
	 * @param string      $user_text
	 * @param string|null $system  Override the channel voice prompt + contract.
	 * @param bool        $raw     Return decoded JSON as-is instead of a parsed package.
	 */
	private static function call( $user_text, $system = null, $raw = false, $provider = 'gemini' ) {
		if ( null === $system ) {
			$system = TW_Settings::prompt_for_ai( 'prompt' ) . self::output_contract();
		}
		$use_schema = ! $raw && null !== $system && false !== strpos( (string) $system, 'OUTPUT FORMAT' );
		if ( 'openai' === self::text_provider( $provider ) ) {
			$result = self::openai_chat( TW_Settings::get( 'openai_model' ), $system, $user_text, $raw );
		} else {
			$gen = array(
				'responseMimeType' => 'application/json',
				'temperature'      => 0.9,
				'maxOutputTokens'  => 8192,
			);
			if ( $use_schema || ! $raw ) {
				$gen['responseSchema'] = self::PACKAGE_SCHEMA;
			}
			$result = self::request(
				TW_Settings::get( 'model' ),
				$system,
				array( array( 'text' => $user_text ) ),
				$gen,
				$raw ? true : false
			);
			if ( is_wp_error( $result ) ) {
				// Rate limits must surface clearly — do not cascade to other models or OpenAI.
				if ( 'tw_ai_rate' === $result->get_error_code() ) {
					return $result;
				}
				$result = self::openai_after_gemini( $result, $system, $user_text, $raw );
			}
		}
		if ( is_wp_error( $result ) || $raw ) {
			return $result;
		}
		$pkg = self::parse_package( is_string( $result ) ? $result : wp_json_encode( $result ) );
		if ( is_wp_error( $pkg ) ) {
			return $pkg;
		}
		return self::repair_package_fields( $pkg, $user_text, $system, $provider );
	}

	/**
	 * Which package keys are empty/invalid after parse.
	 *
	 * @param array $pkg
	 * @return string[]
	 */
	private static function missing_package_fields( array $pkg ) {
		$missing = array();
		if ( empty( $pkg['titles'] ) || '' === trim( (string) ( $pkg['title'] ?? '' ) ) ) {
			$missing[] = 'titles';
		}
		if ( '' === trim( (string) ( $pkg['body'] ?? '' ) ) ) {
			$missing[] = 'body';
		}
		if ( empty( $pkg['tags'] ) ) {
			$missing[] = 'tags';
		}
		if ( empty( $pkg['hashtags'] ) ) {
			$missing[] = 'hashtags';
		}
		// chapters may legitimately be empty when no timestamps exist.
		return $missing;
	}

	/**
	 * One follow-up call for missing fields only (not a full regenerate).
	 *
	 * @param array  $pkg
	 * @param string $user_text
	 * @param string $system
	 * @param string $provider
	 * @return array|WP_Error
	 */
	private static function repair_package_fields( array $pkg, $user_text, $system, $provider ) {
		$missing = self::missing_package_fields( $pkg );
		if ( ! $missing ) {
			return $pkg;
		}
		// Repair one field at a time to keep the follow-up tiny.
		$field = $missing[0];
		$ask   = "The previous JSON was missing or invalid for: {$field}.\n"
			. "Return ONLY a JSON object with that key filled correctly (same rules as the output contract). "
			. "Do not regenerate other fields.\n\n"
			. "CONTEXT:\n" . mb_substr( (string) $user_text, 0, 12000 );

		$partial_schema = array(
			'type'       => 'OBJECT',
			'properties' => array(),
			'required'   => array( $field ),
		);
		if ( 'titles' === $field ) {
			$partial_schema['properties']['titles']          = self::PACKAGE_SCHEMA['properties']['titles'];
			$partial_schema['properties']['suggested_title'] = self::PACKAGE_SCHEMA['properties']['suggested_title'];
			$partial_schema['required']                      = array( 'titles', 'suggested_title' );
		} else {
			$partial_schema['properties'][ $field ] = self::PACKAGE_SCHEMA['properties'][ $field ];
		}

		if ( 'openai' === self::text_provider( $provider ) ) {
			$fix = self::openai_chat( TW_Settings::get( 'openai_model' ), $system, $ask, true );
		} else {
			$fix = self::request(
				TW_Settings::get( 'model' ),
				$system,
				array( array( 'text' => $ask ) ),
				array(
					'responseMimeType' => 'application/json',
					'responseSchema'   => $partial_schema,
					'temperature'      => 0.6,
					'maxOutputTokens'  => 4096,
				),
				true,
				false
			);
		}
		if ( is_wp_error( $fix ) || ! is_array( $fix ) ) {
			return $pkg; // Keep what we have rather than failing the whole generate.
		}
		$merged = self::parse_package( wp_json_encode( array_merge( $pkg, $fix ) ) );
		return is_wp_error( $merged ) ? $pkg : $merged;
	}

	/** True when Gemini is overloaded or asking the caller to retry shortly. */
	private static function demand_message( $msg ) {
		$msg = strtolower( (string) $msg );
		foreach ( array( 'high demand', 'unavailable', 'overloaded', 'resource exhausted', 'try again later', 'busy right now', 'temporarily', 'did not finish', 'did not answer', 'timed out' ) as $bit ) {
			if ( false !== strpos( $msg, $bit ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * When Gemini is busy/silent and an OpenAI key exists, finish the job with ChatGPT.
	 *
	 * @param WP_Error $gemini_error
	 * @param string   $system
	 * @param string   $user_text
	 * @param bool     $raw
	 * @param array    $images
	 * @return mixed|WP_Error
	 */
	private static function openai_after_gemini( WP_Error $gemini_error, $system, $user_text, $raw, array $images = array() ) {
		if ( 'tw_ai_rate' === $gemini_error->get_error_code() ) {
			return $gemini_error;
		}
		if ( ! self::demand_message( $gemini_error->get_error_message() ) ) {
			return $gemini_error;
		}
		if ( ! TW_Settings::get( 'openai_key' ) ) {
			return $gemini_error;
		}
		$openai = self::openai_chat( TW_Settings::get( 'openai_model' ), $system, $user_text, $raw, $images );
		if ( is_wp_error( $openai ) ) {
			return new WP_Error(
				'tw_ai',
				$gemini_error->get_error_message() . ' ChatGPT fallback also failed: ' . $openai->get_error_message()
			);
		}
		return $openai;
	}

	/**
	 * Low-level Gemini generateContent call.
	 *
	 * @param string      $model
	 * @param string|null $system
	 * @param array       $parts
	 * @param array       $gen_config
	 * @param bool|string $mode true = decoded JSON, false = package text for parse_package path via call(), 'image' = first image part, 'text' = raw text.
	 * @param bool        $allow_fallback When a text model is busy or times out, try TEXT_FALLBACKS.
	 * @return mixed|WP_Error
	 */
	private static function request( $model, $system, array $parts, array $gen_config, $mode = false, $allow_fallback = true ) {
		self::$last_usage = null;
		$key = TW_Settings::get( 'gemini_key' );
		if ( ! $key ) {
			$where = TW_Context::is_user() ? 'your account settings' : 'TubeWriter > Settings';
			return new WP_Error( 'tw_ai', 'Add your Gemini API key in ' . $where . '.' );
		}
		if ( ! $parts ) {
			return new WP_Error( 'tw_ai', 'Nothing to send to Gemini.' );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		$image     = ( 'image' === $mode );
		$timeout   = $image ? 150 : 90;
		// Images: up to 3 tries. Text: one attempt + at most one 429 backoff retry on the same model.
		$max_tries = $image ? 3 : 2;

		$body = array(
			'contents'         => array(
				array(
					'role'  => 'user',
					'parts' => $parts,
				),
			),
			'generationConfig' => $gen_config,
		);
		if ( null !== $system && '' !== trim( (string) $system ) ) {
			$body['systemInstruction'] = array( 'parts' => array( array( 'text' => $system ) ) );
		}

		$url     = sprintf( self::ENDPOINT, rawurlencode( $model ) );
		$payload = wp_json_encode( $body );
		$data    = null;
		$code    = 0;
		$retried_429 = false;

		for ( $try = 1; $try <= $max_tries; $try++ ) {
			if ( class_exists( 'TW_Usage' ) ) {
				TW_Usage::record_gemini();
			}
			$response = wp_remote_post(
				$url,
				array(
					'timeout' => $timeout,
					'headers' => array(
						'Content-Type'   => 'application/json',
						'x-goog-api-key' => $key,
					),
					'body'    => $payload,
				)
			);

			if ( is_wp_error( $response ) ) {
				$err = $response->get_error_message();
				if ( false !== stripos( $err, 'timed out' ) || false !== stripos( $err, 'cURL error 28' ) ) {
					return new WP_Error( 'tw_ai', 'Gemini did not answer (the request timed out). Nothing was changed. Pick ChatGPT next to Generate and try that, or wait and retry.' );
				}
				return new WP_Error( 'tw_ai', 'Could not reach Gemini: ' . $err );
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$raw_body = wp_remote_retrieve_body( $response );
			$data = json_decode( $raw_body, true );

			if ( $code < 400 ) {
				break;
			}

			$raw = is_array( $data ) ? (string) ( $data['error']['message'] ?? ( 'HTTP ' . $code ) ) : ( 'HTTP ' . $code );

			// 429: honor retryDelay once, then fail clearly. No model failover loops.
			if ( 429 === $code ) {
				$delay = self::retry_delay_seconds( $data, $raw );
				$limit = self::rate_limit_kind( $raw );
				if ( ! $image && ! $retried_429 && $allow_fallback ) {
					$retried_429 = true;
					if ( $delay > 0 ) {
						sleep( min( 60, $delay ) );
					} else {
						sleep( 5 );
					}
					continue;
				}
				$when = $delay > 0 ? ( 'Try again in about ' . $delay . ' seconds.' ) : 'Try again in a minute (or tomorrow if the daily free-tier limit was hit).';
				$msg  = 'Gemini rate limit hit'
					. ( $limit ? ' (' . $limit . ')' : '' )
					. '. Nothing was changed. ' . $when
					. ' Prefer Gemini 3.5 Flash Lite in Settings, or switch to ChatGPT. '
					. wp_strip_all_tags( $raw );
				if ( class_exists( 'TW_Usage' ) ) {
					TW_Usage::maybe_mail_gemini_429( $msg );
				}
				return new WP_Error( 'tw_ai_rate', $msg );
			}

			$busy = in_array( $code, array( 500, 503 ), true ) || self::demand_message( $raw );
			if ( $image && $busy && $try < $max_tries ) {
				sleep( 2 * $try );
				continue;
			}

			if ( $busy ) {
				$msg = 'This model is busy right now. Spikes in demand are usually temporary. Nothing was changed. Wait a minute and try again.';
			} elseif ( 404 === $code ) {
				$msg = 'Gemini model "' . $model . '" not found. Check the model name in Settings. ' . $raw;
			} elseif ( 400 === $code || 403 === $code ) {
				$msg = 'Gemini rejected the request. Check your API key and model in Settings. ' . $raw;
			} else {
				$msg = $raw;
			}
			return new WP_Error( 'tw_ai', wp_strip_all_tags( $msg ) );
		}

		if ( ! empty( $data['usageMetadata'] ) && is_array( $data['usageMetadata'] ) ) {
			$um = $data['usageMetadata'];
			self::remember_usage(
				array(
					'provider'     => 'gemini',
					'model'        => $model,
					'prompt'       => (int) ( $um['promptTokenCount'] ?? 0 ),
					'completion'   => (int) ( $um['candidatesTokenCount'] ?? 0 ),
					'total'        => (int) ( $um['totalTokenCount'] ?? 0 ),
					'reused_cache' => (int) ( $um['cachedContentTokenCount'] ?? 0 ),
				)
			);
		}

		$parts_out = $data['candidates'][0]['content']['parts'] ?? array();
		if ( 'image' === $mode ) {
			foreach ( $parts_out as $part ) {
				$blob = $part['inlineData'] ?? $part['inline_data'] ?? null;
				if ( ! is_array( $blob ) || empty( $blob['data'] ) ) {
					continue;
				}
				$mime = (string) ( $blob['mimeType'] ?? $blob['mime_type'] ?? 'image/png' );
				return array(
					'mime' => $mime,
					'data' => (string) $blob['data'],
				);
			}
			$text = '';
			foreach ( $parts_out as $part ) {
				if ( empty( $part['thought'] ) ) {
					$text .= $part['text'] ?? '';
				}
			}
			$reason = $data['candidates'][0]['finishReason'] ?? ( $data['promptFeedback']['blockReason'] ?? 'unknown' );
			$extra  = trim( $text ) !== '' ? ' Gemini said: ' . wp_strip_all_tags( mb_substr( $text, 0, 300 ) ) : '';
			return new WP_Error( 'tw_ai', 'Gemini returned no image (reason: ' . $reason . ').' . $extra );
		}

		$text = '';
		foreach ( $parts_out as $part ) {
			if ( ! empty( $part['thought'] ) ) {
				continue;
			}
			$text .= $part['text'] ?? '';
		}
		$reason = (string) ( $data['candidates'][0]['finishReason'] ?? ( $data['promptFeedback']['blockReason'] ?? '' ) );
		if ( '' === trim( $text ) ) {
			$reason = $reason !== '' ? $reason : 'unknown';
			return new WP_Error( 'tw_ai', 'Gemini returned nothing (reason: ' . $reason . '). Try again.' );
		}
		if ( 'MAX_TOKENS' === $reason ) {
			return new WP_Error( 'tw_ai', 'Gemini ran out of output room and cut the answer short. Nothing was changed. Click Generate again.' );
		}

		if ( true === $mode ) {
			$json = json_decode( preg_replace( '/^```(?:json)?\s*|\s*```$/', '', trim( $text ) ), true );
			return is_array( $json ) ? $json : new WP_Error( 'tw_ai', 'The AI answer was not valid JSON. Try again.' );
		}

		return $text;
	}

	/**
	 * Parse retryDelay from a Gemini error body ("17s", "1.5s", RetryInfo, etc.).
	 *
	 * @param array|null $data
	 * @param string     $raw_message
	 * @return int Seconds to wait (0 if unknown).
	 */
	private static function retry_delay_seconds( $data, $raw_message = '' ) {
		$candidates = array();
		if ( is_array( $data ) ) {
			foreach ( (array) ( $data['error']['details'] ?? array() ) as $detail ) {
				if ( ! is_array( $detail ) ) {
					continue;
				}
				if ( ! empty( $detail['retryDelay'] ) ) {
					$candidates[] = (string) $detail['retryDelay'];
				}
			}
			if ( ! empty( $data['error']['message'] ) ) {
				$candidates[] = (string) $data['error']['message'];
			}
		}
		$candidates[] = (string) $raw_message;
		foreach ( $candidates as $text ) {
			if ( preg_match( '/retryDelay["\s:]*([0-9]+(?:\.[0-9]+)?)s/i', $text, $m ) ) {
				return max( 1, (int) ceil( (float) $m[1] ) );
			}
			if ( preg_match( '/retry(?:\s+in)?\s+([0-9]+(?:\.[0-9]+)?)\s*s/i', $text, $m ) ) {
				return max( 1, (int) ceil( (float) $m[1] ) );
			}
		}
		return 0;
	}

	/**
	 * Best-effort label for which Gemini free-tier limit was hit.
	 *
	 * @param string $raw
	 * @return string per-minute|per-day|''
	 */
	private static function rate_limit_kind( $raw ) {
		$raw = strtolower( (string) $raw );
		if ( false !== strpos( $raw, 'per day' ) || false !== strpos( $raw, 'perday' ) || false !== strpos( $raw, 'daily' ) || false !== strpos( $raw, 'rpd' ) ) {
			return 'per-day free-tier limit';
		}
		if ( false !== strpos( $raw, 'per minute' ) || false !== strpos( $raw, 'perminute' ) || false !== strpos( $raw, 'rpm' ) || false !== strpos( $raw, 'rate limit' ) ) {
			return 'per-minute free-tier limit';
		}
		if ( false !== strpos( $raw, 'quota' ) || false !== strpos( $raw, 'resource_exhausted' ) || false !== strpos( $raw, 'resource exhausted' ) ) {
			return 'quota / resource exhausted';
		}
		return '';
	}

	/**
	 * @param array $images
	 * @return array|WP_Error
	 */
	private static function normalize_images( array $images ) {
		$out   = array();
		$allow = array( 'image/png', 'image/jpeg', 'image/jpg', 'image/webp', 'image/gif' );
		foreach ( array_slice( $images, 0, 2 ) as $img ) {
			if ( ! is_array( $img ) ) {
				continue;
			}
			$mime = strtolower( (string) ( $img['mime'] ?? '' ) );
			$data = (string) ( $img['data'] ?? '' );
			if ( 0 === strpos( $data, 'data:' ) ) {
				if ( preg_match( '#^data:([^;]+);base64,(.+)$#s', $data, $m ) ) {
					$mime = strtolower( $m[1] );
					$data = $m[2];
				}
			}
			$data = preg_replace( '/\s+/', '', $data );
			if ( 'image/jpg' === $mime ) {
				$mime = 'image/jpeg';
			}
			if ( ! in_array( $mime, $allow, true ) || '' === $data ) {
				return new WP_Error( 'tw_ai', 'Screenshots must be PNG, JPEG, WebP or GIF.' );
			}
			// Rough size guard: ~5MB decoded.
			if ( strlen( $data ) > 7 * 1024 * 1024 ) {
				return new WP_Error( 'tw_ai', 'A screenshot is too large. Paste a smaller crop or lower resolution.' );
			}
			$out[] = array( 'mime' => $mime, 'data' => $data );
		}
		return $out;
	}

	private static function image_parts( array $images ) {
		$parts = array();
		foreach ( $images as $img ) {
			$parts[] = array(
				'inlineData' => array(
					'mimeType' => $img['mime'],
					'data'     => $img['data'],
				),
			);
		}
		return $parts;
	}

	/** Parse and normalize the model's JSON into the package shape the UI uses. */
	public static function parse_package( $text ) {
		$text = trim( $text );
		$text = preg_replace( '/^```(?:json)?\s*|\s*```$/', '', $text );
		$json = json_decode( $text, true );
		if ( ! is_array( $json ) ) {
			$start = strpos( $text, '{' );
			$end   = strrpos( $text, '}' );
			if ( false !== $start && false !== $end ) {
				$json = json_decode( substr( $text, $start, $end - $start + 1 ), true );
			}
		}
		if ( ! is_array( $json ) ) {
			return new WP_Error( 'tw_ai', 'The AI answer was not valid JSON. Click Generate again.' );
		}

		$cap_title = static function ( $t ) {
			$t = TW_Validator::clean_text( (string) $t );
			if ( mb_strlen( $t ) > TW_Validator::TITLE_MAX ) {
				$t = mb_substr( $t, 0, TW_Validator::TITLE_MAX );
			}
			return $t;
		};
		$titles = array_values( array_filter( array_map( $cap_title, (array) ( $json['titles'] ?? array() ) ) ) );
		$chosen = $cap_title( (string) ( $json['suggested_title'] ?? ( $titles[0] ?? '' ) ) );
		if ( $chosen && ! in_array( $chosen, $titles, true ) ) {
			array_unshift( $titles, $chosen );
		}

		$chapters = array();
		foreach ( (array) ( $json['chapters'] ?? array() ) as $c ) {
			if ( is_array( $c ) ) {
				$chapters[] = array( 'time' => (string) ( $c['time'] ?? '' ), 'label' => (string) ( $c['label'] ?? '' ) );
			} elseif ( is_string( $c ) ) {
				$chapters = array_merge( $chapters, TW_Validator::chapters_from_text( $c ) );
			}
		}

		$tags = $json['tags'] ?? array();
		if ( is_string( $tags ) ) {
			$tags = explode( ',', $tags );
		}
		$hashtags = $json['hashtags'] ?? array();
		if ( is_string( $hashtags ) ) {
			$hashtags = preg_split( '/\s+/', $hashtags );
		}

		return array(
			'titles'           => $titles,
			'title'            => $chosen,
			'body'             => (string) ( $json['body'] ?? '' ),
			'chapters_heading' => (string) ( $json['chapters_heading'] ?? '' ),
			'chapters'         => $chapters,
			'tags'             => array_values( array_map( 'strval', (array) $tags ) ),
			'hashtags'         => array_values( array_map( 'strval', (array) $hashtags ) ),
		);
	}
}

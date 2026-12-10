<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Review, publish and undo.
 *
 * Safety model:
 * - Review compares the live video on YouTube with what TubeWriter will write, field by field.
 * - Publish refuses to run if the live video changed after Review (fingerprint check).
 * - A backup of the live details is saved BEFORE anything is written.
 * - TubeWriter never deletes videos, playlists or playlist entries. It only updates and adds.
 */
class TW_Plan {

	/**
	 * Build what will happen, without changing anything.
	 *
	 * @param array $video Live video resource.
	 * @param array $pkg   Package from the editor.
	 * @param array $opts  language, category, playlist{}, schedule{}.
	 * @return array{errors: string[], warnings: string[], rows: array, actions: string[], details: array, schedule: array, playlist: array, fingerprint: string, current: array}
	 */
	public static function build( array $video, array $pkg, array $opts, $duration ) {
		$current = TW_YouTube::snapshot( $video );
		$check   = TW_Validator::check( $pkg, $duration );
		$errors  = $check['errors'];
		$warn    = $check['warnings'];

		$lang = (string) ( $opts['language'] ?? TW_Settings::get( 'default_language' ) );
		if ( ! isset( TW_Settings::LANGUAGES[ $lang ] ) ) {
			$lang = 'en';
		}
		$cat = (string) ( $opts['category'] ?? TW_Settings::get( 'default_category' ) );
		if ( ! isset( TW_Settings::CATEGORIES[ $cat ] ) ) {
			$cat = $current['categoryId'] ?: '20';
		}

		$details = array(
			'title'                => $check['pkg']['title'],
			'description'          => $check['description'],
			'tags'                 => $check['pkg']['tags'],
			'categoryId'           => $cat,
			'defaultLanguage'      => $lang,
			'defaultAudioLanguage' => $lang,
		);

		// Go live: keep, schedule for later, or publish now.
		// Scheduling is allowed from Private or Unlisted; the write sets private + publishAt
		// (or public for "now"). Public videos stay locked to "Leave as is".
		$schedule = array( 'mode' => 'keep', 'at' => '', 'label' => '' );
		$sched_in = (array) ( $opts['schedule'] ?? array() );
		$sched_mode = (string) ( $sched_in['mode'] ?? 'keep' );
		$can_go_live = TW_YouTube::can_schedule_from_privacy( $current['privacyStatus'] );
		// Already public: treat leftover Publish now / Schedule as "Leave as is" so a
		// playlist-only retry after a partial publish is not blocked.
		if ( in_array( $sched_mode, array( 'now', 'set' ), true ) && 'public' === $current['privacyStatus'] ) {
			$warn[]     = 'This video is already public. Go live was left as is so other changes (like playlist) can still apply.';
			$sched_mode = 'keep';
		}
		if ( 'now' === $sched_mode ) {
			if ( ! $can_go_live ) {
				$errors[] = 'This video is ' . $current['privacyStatus'] . ', so it can\'t be published now from here. Set privacy to Private or Unlisted first, or set Go live to "Leave as is".';
			} else {
				$schedule['mode']  = 'now';
				$schedule['label'] = 'Public now';
			}
		} elseif ( 'set' === $sched_mode ) {
			if ( ! $can_go_live ) {
				$errors[] = 'This video is ' . $current['privacyStatus'] . ', so it can\'t be scheduled. Set privacy to Private or Unlisted first, or set Go live to "Leave as is".';
			} else {
				try {
					$tz = TW_Settings::timezone();
					$dt = TW_Calendar::local_datetime( (string) ( $sched_in['date'] ?? '' ), (string) ( ! empty( $sched_in['time'] ) ? $sched_in['time'] : TW_Settings::get( 'default_time' ) ) );
					if ( is_wp_error( $dt ) ) { throw new Exception( $dt->get_error_message() ); }
					if ( $dt->getTimestamp() <= time() + 5 * MINUTE_IN_SECONDS ) {
						$errors[] = 'The schedule time is in the past or less than 5 minutes away. Pick a later time.';
					} else {
						$schedule['label'] = wp_date( 'D M j, Y g:ia T', $dt->getTimestamp(), $tz );
						$dt = $dt->setTimezone( new DateTimeZone( 'UTC' ) );
						$schedule['mode'] = 'set';
						$schedule['at']   = $dt->format( 'Y-m-d\TH:i:s\Z' );
					}
				} catch ( Exception $e ) {
					$errors[] = 'Pick a date and time for the schedule.';
				}
			}
		}

		// Optional privacy flip (keep schedule). Used by Muse dry-run/push and review.
		$want_privacy = (string) ( $opts['privacy'] ?? '' );
		if ( $want_privacy && ! in_array( $want_privacy, TW_YouTube::PRIVACY_VALUES, true ) ) {
			$errors[]     = 'privacy must be private, unlisted, or public.';
			$want_privacy = '';
		}
		if ( $want_privacy && 'keep' !== $schedule['mode'] ) {
			// Schedule/now already owns status; ignore a conflicting privacy opt.
			$want_privacy = '';
		}

		// Playlist.
		$playlist = array( 'mode' => 'none' );
		$pl_in    = (array) ( $opts['playlist'] ?? array() );
		$pl_mode  = $pl_in['mode'] ?? 'none';
		if ( 'existing' === $pl_mode ) {
			if ( empty( $pl_in['id'] ) ) {
				$errors[] = 'Pick a playlist, or set Playlist to "Leave playlists as they are".';
			} else {
				$playlist = array( 'mode' => 'existing', 'id' => sanitize_text_field( $pl_in['id'] ), 'title' => sanitize_text_field( $pl_in['title'] ?? '' ) );
			}
		} elseif ( 'new' === $pl_mode ) {
			$pl_title = TW_Validator::clean_text( trim( (string) ( $pl_in['new_title'] ?? '' ) ) );
			if ( '' === $pl_title ) {
				$errors[] = 'Give the new playlist a title.';
			} elseif ( mb_strlen( $pl_title ) > 150 ) {
				$errors[] = 'Playlist titles max out at 150 characters.';
			} else {
				$playlist = array(
					'mode'        => 'new',
					'title'       => $pl_title,
					'description' => TW_Validator::clean_text( (string) ( $pl_in['new_desc'] ?? '' ) ),
					'privacy'     => in_array( $pl_in['privacy'] ?? '', array( 'public', 'unlisted', 'private' ), true ) ? $pl_in['privacy'] : 'public',
				);
			}
		}

		// Field-by-field comparison.
		$lang_name = function ( $code ) {
			return '' === $code ? '(not set)' : ( TW_Settings::LANGUAGES[ $code ] ?? $code );
		};
		$cat_name = function ( $id ) {
			return TW_Settings::CATEGORIES[ $id ] ?? ( 'Category ' . $id );
		};
		$current_sched = $current['publishAt'] ? wp_date( 'D M j, Y g:ia T', strtotime( $current['publishAt'] ), TW_Settings::timezone() ) : ( 'private' === $current['privacyStatus'] ? 'Private, not scheduled' : ucfirst( $current['privacyStatus'] ) );
		$next_sched    = $current_sched;
		if ( 'now' === $schedule['mode'] ) {
			$next_sched = 'Public now';
		} elseif ( 'set' === $schedule['mode'] ) {
			$from = 'unlisted' === $current['privacyStatus'] ? ' (from Unlisted → Private until then)' : '';
			$next_sched = 'Goes public ' . $schedule['label'] . $from;
		}

		$next_privacy = $current['privacyStatus'];
		if ( 'now' === $schedule['mode'] ) {
			$next_privacy = 'public';
		} elseif ( 'set' === $schedule['mode'] ) {
			$next_privacy = 'private'; // scheduled until publishAt
		} elseif ( $want_privacy ) {
			$next_privacy = $want_privacy;
		}

		$rows = array(
			self::row( 'title', 'Title', $current['title'], $details['title'] ),
			self::row( 'description', 'Description', $current['description'], $details['description'] ),
			self::row( 'tags', 'Tags', implode( ', ', $current['tags'] ), implode( ', ', $details['tags'] ) ),
			self::row( 'category', 'Category', $cat_name( $current['categoryId'] ), $cat_name( $cat ) ),
			self::row( 'language', 'Video language', $lang_name( $current['defaultLanguage'] ), $lang_name( $lang ) ),
			self::row( 'audio', 'Audio language', $lang_name( $current['defaultAudioLanguage'] ), $lang_name( $lang ) ),
			self::row( 'privacy', 'Visibility', ucfirst( $current['privacyStatus'] ), ucfirst( $next_privacy ) ),
			self::row( 'schedule', 'Go live', $current_sched, $next_sched ),
		);
		// Mode none means this publish skips playlist writes; existing membership is kept.
		$pl_text = 'Leave playlists as they are';
		if ( 'existing' === $playlist['mode'] ) {
			$pl_text = 'Add to "' . $playlist['title'] . '"';
		} elseif ( 'new' === $playlist['mode'] ) {
			$pl_text = 'Create ' . $playlist['privacy'] . ' playlist "' . $playlist['title'] . '" and add this video';
		}
		$rows[] = array(
			'key'     => 'playlist',
			'label'   => 'Playlist',
			'current' => 'Existing membership kept',
			'next'    => $pl_text,
			'changed' => 'none' !== $playlist['mode'],
		);

		// Plain English action list for the confirm step.
		$actions = array();
		foreach ( $rows as $r ) {
			if ( ! $r['changed'] ) {
				continue;
			}
			switch ( $r['key'] ) {
				case 'title':
					$actions[] = 'Replace the title with "' . $details['title'] . '"';
					break;
				case 'description':
					$actions[] = 'Replace the whole description (' . strlen( $details['description'] ) . ' bytes)';
					break;
				case 'tags':
					$actions[] = 'Replace the tags with ' . count( $details['tags'] ) . ' new tags';
					break;
				case 'category':
					$actions[] = 'Set category to ' . $cat_name( $cat );
					break;
				case 'language':
					$actions[] = 'Set video language to ' . $lang_name( $lang );
					break;
				case 'audio':
					$actions[] = 'Set audio language to ' . $lang_name( $lang );
					break;
				case 'privacy':
					// Schedule/now already describe the visibility shift; only list a standalone flip.
					if ( 'keep' === $schedule['mode'] && $want_privacy ) {
						$actions[] = 'Set visibility to ' . $want_privacy;
					}
					break;
				case 'schedule':
					if ( 'now' === $schedule['mode'] ) {
						$actions[] = 'Make it public now (goes live as soon as this publish finishes)';
					} elseif ( 'unlisted' === $current['privacyStatus'] ) {
						$actions[] = 'Set to private and schedule it for ' . $schedule['label'] . ' (stays private until then — not live on publish)';
					} else {
						$actions[] = 'Schedule it for ' . $schedule['label'] . ' (stays private until then — not live on publish)';
					}
					break;
				case 'playlist':
					$actions[] = $pl_text;
					break;
			}
		}
		if ( ! $actions ) {
			$warn[] = 'Nothing would change. Everything already matches YouTube.';
		}

		return array(
			'errors'      => array_values( array_unique( $errors ) ),
			'warnings'    => array_values( array_unique( $warn ) ),
			'rows'        => $rows,
			'actions'     => $actions,
			'details'     => $details,
			'schedule'    => $schedule,
			'outcome'     => self::publish_outcome( $schedule, $current ),
			'privacy'     => $want_privacy,
			'playlist'    => $playlist,
			'fingerprint' => TW_YouTube::fingerprint( $current ),
			'current'     => $current,
			'pkg'         => $check['pkg'],
		);
	}

	/**
	 * Plain-English go-live outcome for Review / Publish UI.
	 * Separates "details are written" from "video goes public".
	 *
	 * @param array $schedule Plan schedule slice (mode, at, label).
	 * @param array $current  Live snapshot.
	 * @return array{kind: string, label: string, headline: string, detail: string, button: string}
	 */
	private static function publish_outcome( array $schedule, array $current ) {
		$mode  = (string) ( $schedule['mode'] ?? 'keep' );
		$label = (string) ( $schedule['label'] ?? '' );
		$existing = '';
		if ( ! empty( $current['publishAt'] ) && strtotime( $current['publishAt'] ) > time() ) {
			$existing = wp_date( 'D M j, Y g:ia T', strtotime( $current['publishAt'] ), TW_Settings::timezone() );
		}

		if ( 'now' === $mode ) {
			return array(
				'kind'     => 'live_now',
				'label'    => $label ?: 'Public now',
				'headline' => 'Goes live when you publish',
				'detail'   => 'Confirming writes the details and makes this video public on YouTube right away.',
				'button'   => 'Publish & go live',
			);
		}
		if ( 'set' === $mode ) {
			return array(
				'kind'     => 'scheduled',
				'label'    => $label,
				'headline' => 'Details publish now — video stays scheduled',
				'detail'   => 'Confirming saves the listing to YouTube and schedules it for ' . $label . '. It will not go live until that time.',
				'button'   => 'Publish & schedule',
			);
		}
		if ( $existing ) {
			return array(
				'kind'     => 'keep_scheduled',
				'label'    => $existing,
				'headline' => 'Details publish now — still scheduled',
				'detail'   => 'Confirming updates the listing only. The video stays scheduled for ' . $existing . ' and will not go live when you publish.',
				'button'   => 'Publish changes (still scheduled)',
			);
		}
		return array(
			'kind'     => 'details_only',
			'label'    => '',
			'headline' => 'Details publish — visibility unchanged',
			'detail'   => 'Confirming updates the listing on YouTube. Go live was left as is, so visibility and schedule do not change.',
			'button'   => 'Publish changes',
		);
	}

	/** Build a schedule-only review exclusively from the live snapshot. Never reads editor state. */
	public static function build_schedule( array $video, $date, $time ) {
		$current = TW_YouTube::snapshot( $video );
		$errors = array();
		$dt = TW_Calendar::local_datetime( $date, $time );
		if ( is_wp_error( $dt ) ) { $errors[] = $dt->get_error_message(); }
		elseif ( $dt->getTimestamp() < time() + 15 * MINUTE_IN_SECONDS ) { $errors[] = 'Choose a time at least 15 minutes from now.'; }
		if ( ! in_array( $current['privacyStatus'], array( 'private', 'unlisted' ), true ) ) { $errors[] = 'Published videos cannot be moved. Choose a draft or scheduled video.'; }
		if ( ! empty( $current['publishAt'] ) && strtotime( $current['publishAt'] ) < time() + 15 * MINUTE_IN_SECONDS ) { $errors[] = 'This video goes live in under 15 minutes and cannot be moved.'; }
		$at = is_wp_error( $dt ) ? '' : $dt->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
		$label = is_wp_error( $dt ) ? '' : wp_date( 'D M j, Y g:ia T', $dt->getTimestamp(), TW_Settings::user_timezone() );
		$details = array_intersect_key( $current, array_flip( array( 'title', 'description', 'tags', 'categoryId', 'defaultLanguage', 'defaultAudioLanguage' ) ) );
		$schedule = array( 'mode' => 'set', 'at' => $at, 'label' => $label );
		return array(
			'errors'      => $errors,
			'warnings'    => array(),
			'details'     => $details,
			'current'     => $current,
			'fingerprint' => TW_YouTube::fingerprint( $current ),
			'schedule'    => $schedule,
			'outcome'     => self::publish_outcome( $schedule, $current ),
			'privacy'     => '',
			'playlist'    => array( 'mode' => 'none' ),
			'actions'     => array( 'Schedule this video for ' . $label . ' (stays private until then — not live on confirm)' ),
			'rows'        => array( self::row( 'schedule', 'Schedule', $current['publishAt'] ?: 'Not scheduled', $label ) ),
		);
	}

	private static function row( $key, $label, $current, $next ) {
		return array(
			'key'     => $key,
			'label'   => $label,
			'current' => (string) $current,
			'next'    => (string) $next,
			'changed' => (string) $current !== (string) $next,
		);
	}

	/**
	 * Publish. Re-checks everything against the live video, backs it up, then writes.
	 *
	 * @return array{ok: bool, results: array, backup: string, message: string}|WP_Error
	 */
	/**
	 * @param string     $video_id
	 * @param array      $pkg
	 * @param array      $opts
	 * @param int        $duration
	 * @param string     $fingerprint
	 * @param bool       $schedule_only
	 * @param array|null $prefetched Optional live video from a prior get_video (avoids a second list call).
	 */
	public static function publish( $video_id, array $pkg, array $opts, $duration, $fingerprint, $schedule_only = false, $prefetched = null ) {
		$video = ( is_array( $prefetched ) && (string) ( $prefetched['id'] ?? '' ) === (string) $video_id )
			? $prefetched
			: TW_YouTube::get_video( $video_id );
		if ( is_wp_error( $video ) ) {
			return $video;
		}
		$plan = $schedule_only ? self::build_schedule( $video, $opts['schedule']['date'], $opts['schedule']['time'] ) : self::build( $video, $pkg, $opts, $duration );

		if ( ! hash_equals( $plan['fingerprint'], (string) $fingerprint ) ) {
			return new WP_Error( 'tw_stale', 'This video changed on YouTube after you reviewed it (maybe in Studio). Nothing was changed. Go back to Review to see the latest, then publish again.' );
		}
		if ( $plan['errors'] ) {
			return new WP_Error( 'tw_plan', implode( ' ', $plan['errors'] ) );
		}
		if ( ! $plan['actions'] ) {
			return new WP_Error( 'tw_plan', 'Nothing to change. Everything already matches YouTube.' );
		}

		// 1. Backup first. If this fails we stop before touching YouTube.
		$backup = TW_History::start( $video_id, $plan['details']['title'], 'publish', $plan['current'], $plan['actions'] );
		if ( ! TW_History::get( $video_id, $backup ) ) {
			return new WP_Error( 'tw_backup', 'Could not save a backup, so nothing was changed.' );
		}

		$results = array();
		$ok      = true;
		$wrote   = false;
		$write   = null;

		// Skip videos.update when only the playlist action remains (common after a
		// partial publish where listing already landed but playlistItems failed).
		$needs_write = false;
		foreach ( (array) ( $plan['rows'] ?? array() ) as $row ) {
			if ( ! empty( $row['changed'] ) && ( $row['key'] ?? '' ) !== 'playlist' ) {
				$needs_write = true;
				break;
			}
		}

		// 2. Video details, optional privacy, and schedule.
		if ( $needs_write ) {
			$write = TW_YouTube::write_video(
				$video,
				$plan['details'],
				$plan['schedule']['mode'],
				$plan['schedule']['at'],
				(string) ( $plan['privacy'] ?? '' )
			);
			if ( is_wp_error( $write ) ) {
				$results[] = array( 'ok' => false, 'text' => 'Video details NOT updated: ' . $write->get_error_message() );
				$ok        = false;
			} else {
				$wrote     = true;
				$results[] = array( 'ok' => true, 'text' => 'Title, description, tags, category and language updated' );
				if ( ! empty( $plan['privacy'] ) && 'keep' === $plan['schedule']['mode'] ) {
					$results[] = array( 'ok' => true, 'text' => 'Visibility set to ' . $plan['privacy'] );
				}
				if ( 'now' === $plan['schedule']['mode'] ) {
					$results[] = array( 'ok' => true, 'text' => 'Made public on YouTube (live now)' );
				} elseif ( 'set' === $plan['schedule']['mode'] ) {
					$results[] = array( 'ok' => true, 'text' => 'Scheduled for ' . $plan['schedule']['label'] . ' — not live yet' );
				} elseif ( ! empty( $plan['outcome']['kind'] ) && 'keep_scheduled' === $plan['outcome']['kind'] ) {
					$results[] = array( 'ok' => true, 'text' => 'Still scheduled for ' . $plan['outcome']['label'] . ' — not live yet' );
				}
			}
		}

		// 3. Playlist when requested. Still runs after a skipped write (playlist-only
		// retry). Skipped only when a needed video write failed.
		$playlist_id_out = '';
		if ( ( $ok || ! $needs_write ) && 'none' !== $plan['playlist']['mode'] ) {
			$pl_id    = $plan['playlist']['id'] ?? '';
			$pl_title = $plan['playlist']['title'];
			$pl_fresh = false;
			if ( 'new' === $plan['playlist']['mode'] ) {
				$created = TW_YouTube::create_playlist( $pl_title, $plan['playlist']['description'], $plan['playlist']['privacy'] );
				if ( is_wp_error( $created ) ) {
					$results[] = array( 'ok' => false, 'text' => 'Playlist NOT created: ' . $created->get_error_message() );
					$ok        = false;
					$pl_id     = '';
				} else {
					$pl_id           = $created['id'];
					$playlist_id_out = $pl_id;
					$pl_fresh        = true;
					$results[]       = array( 'ok' => true, 'text' => 'Created playlist "' . $pl_title . '"' );
				}
			} else {
				$playlist_id_out = $pl_id;
			}
			if ( $pl_id ) {
				// Fresh playlists often 404 on playlistItems for a second; skip membership check + retry.
				$added = TW_YouTube::add_to_playlist( $pl_id, $video_id, $pl_fresh );
				if ( is_wp_error( $added ) ) {
					$results[] = array( 'ok' => false, 'text' => 'Not added to playlist: ' . $added->get_error_message() );
					$ok        = false;
				} else {
					$results[] = array( 'ok' => true, 'text' => 'already' === $added ? 'Already in "' . $pl_title . '", left as is' : 'Added to "' . $pl_title . '"' );
				}
			}
		}

		TW_History::finish( $video_id, $backup, $results, $ok ? 'done' : 'partial' );

		$outcome = isset( $plan['outcome'] ) && is_array( $plan['outcome'] )
			? $plan['outcome']
			: self::publish_outcome( $plan['schedule'], $plan['current'] );
		if ( $ok ) {
			if ( 'live_now' === $outcome['kind'] ) {
				$message = 'Published and live on YouTube. A backup of the old details was saved first.';
			} elseif ( in_array( $outcome['kind'], array( 'scheduled', 'keep_scheduled' ), true ) ) {
				$message = 'Details published. Scheduled for ' . $outcome['label'] . ' — not live yet. A backup of the old details was saved first.';
			} elseif ( ! $needs_write && 'none' !== $plan['playlist']['mode'] ) {
				$message = 'Playlist updated. Listing details were already on YouTube.';
			} else {
				$message = 'Details published. Visibility and schedule were left as they were. A backup of the old details was saved first.';
			}
		} elseif ( $wrote || ( ! $needs_write && $playlist_id_out ) ) {
			$message = 'Listing is on YouTube, but the playlist step failed. Re-run Review → Publish with Go live set to "Leave as is" to finish the playlist (about 50 API units).';
		} else {
			$message = 'Some steps failed. See below. A backup of the old details was saved first.';
		}

		$out = array(
			'ok'       => $ok,
			'wrote'    => $wrote,
			'schedule' => $plan['schedule'],
			'outcome'  => $outcome,
			'results'  => $results,
			'backup'   => $backup,
			'message'  => $message,
		);
		if ( $playlist_id_out ) {
			$out['playlist_id']    = $playlist_id_out;
			$out['playlist_title'] = $plan['playlist']['title'] ?? '';
		}
		if ( $wrote && ! is_wp_error( $write ) && is_array( $write ) ) {
			$out['video'] = $write;
		}
		return $out;
	}

	/**
	 * Put a backed-up version back. The current live details are backed up first too,
	 * so a restore can itself be undone. Playlists are left alone (TubeWriter never removes).
	 */
	public static function restore( $video_id, $entry_id ) {
		$entry = TW_History::get( $video_id, $entry_id );
		if ( ! $entry ) {
			return new WP_Error( 'tw_restore', 'That backup was not found.' );
		}
		$video = TW_YouTube::get_video( $video_id );
		if ( is_wp_error( $video ) ) {
			return $video;
		}
		$live   = TW_YouTube::snapshot( $video );
		$before = $entry['before'];

		$details = array(
			'title'                => $before['title'],
			'description'          => $before['description'],
			'tags'                 => $before['tags'],
			'categoryId'           => $before['categoryId'],
			'defaultLanguage'      => $before['defaultLanguage'] ?: null,
			'defaultAudioLanguage' => $before['defaultAudioLanguage'] ?: null,
		);

		$schedule = 'keep';
		$at       = '';
		$notes    = array();
		if ( 'private' === $live['privacyStatus'] && 'private' === $before['privacyStatus'] && $live['publishAt'] !== $before['publishAt'] ) {
			if ( '' === $before['publishAt'] ) {
				$schedule = 'clear';
			} elseif ( strtotime( $before['publishAt'] ) > time() + 5 * MINUTE_IN_SECONDS ) {
				$schedule = 'set';
				$at       = $before['publishAt'];
			} else {
				$notes[] = 'The old schedule time has already passed, so the current schedule was left alone.';
			}
		} elseif ( 'private' === $before['privacyStatus'] && in_array( $live['privacyStatus'], array( 'public', 'unlisted' ), true ) ) {
			// Undo a "Publish now". YouTube will not let a once-public video be scheduled again.
			$schedule = 'clear';
			if ( $before['publishAt'] ) {
				$notes[] = 'Made it private again. The old schedule was not put back, because YouTube will not schedule a video that has already been public.';
			}
		} elseif ( $live['privacyStatus'] !== $before['privacyStatus'] ) {
			$notes[] = 'The video is ' . $live['privacyStatus'] . ' now, so its visibility and schedule were left alone.';
		}

		$changes = array( 'Restore the title, description, tags, category and language from ' . wp_date( 'M j g:ia', $entry['time'] ) );
		if ( 'clear' === $schedule ) {
			if ( in_array( $live['privacyStatus'], array( 'public', 'unlisted' ), true ) ) {
				$changes[] = 'Make it private again (not scheduled)';
			} else {
				$changes[] = 'Remove the schedule (back to private, not scheduled)';
			}
		} elseif ( 'set' === $schedule ) {
			$changes[] = 'Put the old schedule back';
		}
		$backup = TW_History::start( $video_id, $before['title'], 'restore', $live, $changes );
		if ( ! TW_History::get( $video_id, $backup ) ) { return new WP_Error( 'tw_backup', 'Could not save a backup, so nothing was changed.' ); }

		$write   = TW_YouTube::write_video( $video, $details, $schedule, $at );
		$results = array();
		$wrote   = ! is_wp_error( $write );
		if ( ! $wrote ) {
			$results[] = array( 'ok' => false, 'text' => 'Restore failed: ' . $write->get_error_message() );
		} else {
			$results[] = array( 'ok' => true, 'text' => 'Restored the version from ' . wp_date( 'M j g:ia', $entry['time'] ) );
		}
		foreach ( $notes as $n ) {
			$results[] = array( 'ok' => true, 'text' => $n );
		}
		$results[] = array( 'ok' => true, 'text' => 'Playlists were not touched. Remove the video from a playlist in Studio if needed.' );
		TW_History::finish( $video_id, $backup, $results, $wrote ? 'done' : 'failed' );

		return array(
			'ok'       => $wrote,
			'wrote'    => $wrote,
			'schedule' => array(
				'mode' => $schedule,
				'at'   => $at,
			),
			'results'  => $results,
			'backup'   => $backup,
		);
	}
}

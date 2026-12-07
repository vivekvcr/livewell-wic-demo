<?php
/**
 * ACF edit screens for slides and slide templates: "Slide settings", "Video, captions,
 * narration and languages" (translations merged by i18n-content.php) and "Template settings"
 * (templates are copied into slides by authoring-templates.php).
 *
 * The question and the layers used to be typed as JSON. Here they are a Flexible Content
 * field (one layout per question type) and a Repeater, bridged to the SAME `_wic_question`
 * and `_wic_layers` JSON the player, WIC_Records::score_answer() and every report read.
 * The question JSON is built by WIC_Authoring::build_question(), the portal editor's own
 * builder, so both editors store one shape and keys added by other modules survive.
 *
 * Translations are one `_wic_i18n` JSON across languages, so they are one group field with a
 * sub-group per language, merged by WIC_I18n::merge_translations() (the old box's own logic).
 * WIC_I18n::sync_source() runs again once ACF has written the narration script, because the
 * stale-translation check on save_post_wic_slide fires before ACF stores anything.
 *
 * URL fields are plain text fields cleaned with esc_url_raw(), as before: ACF's url type
 * would reject the relative URLs the old boxes accepted.
 *
 * Kept as ordinary boxes (actions, not fields): "Start from a template" on slides.
 */

defined( 'ABSPATH' ) || exit;

class WIC_ACF_Slide {

	/** Languages marked reviewed in the current save; sync_source() must not re-flag them. */
	private static $just_reviewed = array();

	public static function init() {
		if ( ! WIC_ACF::active() ) {
			return;
		}
		add_action( 'acf/save_post', array( __CLASS__, 'after_save' ), 20 );
	}

	/** Once ACF has stored the script: re-check translations against the wording now saved. */
	public static function after_save( $post_id ) {
		if ( ! is_numeric( $post_id ) || 'wic_slide' !== get_post_type( (int) $post_id ) || ! class_exists( 'WIC_I18n' ) ) {
			return;
		}
		if ( null === WIC_ACF_Content::posted( 'field_wic_slide_wic_layout' ) && null === WIC_ACF_Content::posted( 'field_wic_i18n_wic_vtt' ) ) {
			return;
		}
		WIC_I18n::sync_source( (int) $post_id, self::$just_reviewed );
		self::$just_reviewed = array();
	}

	/* --------------------------------------------------- question + layers */

	private static function type_labels() {
		return array(
			'mc'    => __( 'Multiple choice (one right answer)', 'wic-tp' ),
			'mr'    => __( 'Multiple response (tick all that apply)', 'wic-tp' ),
			'tf'    => __( 'True / false', 'wic-tp' ),
			'sort'  => __( 'Sort into categories', 'wic-tp' ),
			'match' => __( 'Match pairs', 'wic-tp' ),
		);
	}

	private static function textarea( $name, $label, $rows = 2, $extra = array() ) {
		return array_merge(
			array(
				'name'      => $name,
				'label'     => $label,
				'type'      => 'textarea',
				'rows'      => $rows,
				'new_lines' => '',
			),
			$extra
		);
	}

	/** Fields every question type has, around the type's own answer fields. */
	private static function layout_fields( $type ) {
		$own = array();
		if ( 'mc' === $type || 'mr' === $type ) {
			$own[] = array(
				'name'         => 'options',
				'label'        => __( 'Options', 'wic-tp' ),
				'type'         => 'repeater',
				'layout'       => 'table',
				'button_label' => __( 'Add option', 'wic-tp' ),
				'min'          => 0,
				'instructions' => 'mc' === $type ? __( 'Tick exactly one correct option (use Multiple response for more).', 'wic-tp' ) : __( 'Tick every correct option.', 'wic-tp' ),
				'sub_fields'   => array(
					array(
						'name'    => 'text',
						'label'   => __( 'Option', 'wic-tp' ),
						'type'    => 'text',
						'wrapper' => array( 'width' => '45' ),
					),
					array(
						'name'    => 'correct',
						'label'   => __( 'Correct', 'wic-tp' ),
						'type'    => 'true_false',
						'ui'      => 0,
						'wrapper' => array( 'width' => '10' ),
					),
					array(
						'name'    => 'feedback',
						'label'   => __( 'Feedback if chosen (optional)', 'wic-tp' ),
						'type'    => 'text',
						'wrapper' => array( 'width' => '45' ),
					),
				),
			);
		} elseif ( 'tf' === $type ) {
			$own[] = array(
				'name'    => 'answer',
				'label'   => __( 'The statement is', 'wic-tp' ),
				'type'    => 'true_false',
				'ui'      => 1,
				'ui_on_text'  => __( 'True', 'wic-tp' ),
				'ui_off_text' => __( 'False', 'wic-tp' ),
			);
			$own[] = array(
				'name'    => 'feedback_true',
				'label'   => __( 'Feedback if "True" is chosen (optional)', 'wic-tp' ),
				'type'    => 'text',
				'wrapper' => array( 'width' => '50' ),
			);
			$own[] = array(
				'name'    => 'feedback_false',
				'label'   => __( 'Feedback if "False" is chosen (optional)', 'wic-tp' ),
				'type'    => 'text',
				'wrapper' => array( 'width' => '50' ),
			);
		} elseif ( 'sort' === $type ) {
			$own[] = array(
				'name'         => 'categories',
				'label'        => __( 'Categories', 'wic-tp' ),
				'type'         => 'repeater',
				'layout'       => 'table',
				'button_label' => __( 'Add category', 'wic-tp' ),
				'sub_fields'   => array(
					array(
						'name'  => 'name',
						'label' => __( 'Category', 'wic-tp' ),
						'type'  => 'text',
					),
				),
			);
			$own[] = array(
				'name'         => 'items',
				'label'        => __( 'Items to sort', 'wic-tp' ),
				'type'         => 'repeater',
				'layout'       => 'table',
				'button_label' => __( 'Add item', 'wic-tp' ),
				'instructions' => __( 'Items are shown in this order. Type each item\'s category exactly as named above.', 'wic-tp' ),
				'sub_fields'   => array(
					array(
						'name'    => 'text',
						'label'   => __( 'Item', 'wic-tp' ),
						'type'    => 'text',
						'wrapper' => array( 'width' => '60' ),
					),
					array(
						'name'    => 'category',
						'label'   => __( 'Belongs in', 'wic-tp' ),
						'type'    => 'text',
						'wrapper' => array( 'width' => '40' ),
					),
				),
			);
		} elseif ( 'match' === $type ) {
			$own[] = array(
				'name'         => 'pairs',
				'label'        => __( 'Pairs', 'wic-tp' ),
				'type'         => 'repeater',
				'layout'       => 'table',
				'button_label' => __( 'Add pair', 'wic-tp' ),
				'instructions' => __( 'The right-hand side is shuffled for the learner.', 'wic-tp' ),
				'sub_fields'   => array(
					array(
						'name'  => 'left',
						'label' => __( 'Left', 'wic-tp' ),
						'type'  => 'text',
					),
					array(
						'name'  => 'right',
						'label' => __( 'Matches', 'wic-tp' ),
						'type'  => 'text',
					),
				),
			);
		}
		return array_merge(
			array( self::textarea( 'prompt', __( 'Question', 'wic-tp' ), 3 ) ),
			$own,
			array(
				self::textarea( 'hint', __( 'Hint (optional)', 'wic-tp' ) ),
				self::textarea( 'feedback_correct', __( 'Feedback when right', 'wic-tp' ), 2, array( 'wrapper' => array( 'width' => '50' ) ) ),
				self::textarea( 'feedback_incorrect', __( 'Feedback when wrong', 'wic-tp' ), 2, array( 'wrapper' => array( 'width' => '50' ) ) ),
				array(
					'name'          => 'points',
					'label'         => __( 'Points', 'wic-tp' ),
					'type'          => 'number',
					'min'           => 0,
					'default_value' => 10,
					'wrapper'       => array( 'width' => '25' ),
				),
				array(
					'name'          => 'attempts',
					'label'         => __( 'Attempts allowed', 'wic-tp' ),
					'type'          => 'number',
					'min'           => 1,
					'max'           => 10,
					'default_value' => 2,
					'wrapper'       => array( 'width' => '25' ),
				),
				array(
					'name'          => 'explain_slide',
					'label'         => __( 'If wrong, offer to review slide', 'wic-tp' ),
					'type'          => 'post_object',
					'post_type'     => array( 'wic_slide' ),
					'allow_null'    => 1,
					'multiple'      => 0,
					'return_format' => 'id',
					'ui'            => 1,
					'wrapper'       => array( 'width' => '50' ),
				),
			)
		);
	}

	/** The Layers repeater and the Question flexible content, for a group with key $k. */
	public static function content_fields( $k, $question_label, $conditional = true ) {
		$layouts = array();
		foreach ( self::type_labels() as $type => $label ) {
			$layouts[] = array(
				'name'       => $type,
				'label'      => $label,
				'display'    => 'block',
				'sub_fields' => self::layout_fields( $type ),
			);
		}
		$question = array(
			'name'         => '_wic_question',
			'label'        => $question_label,
			'type'         => 'flexible_content',
			'layouts'      => $layouts,
			'min'          => 0,
			'max'          => 1,
			'button_label' => __( 'Choose the question type', 'wic-tp' ),
			'instructions' => __( 'One question per slide. To change the type, remove it and add the new type.', 'wic-tp' ),
		);
		if ( $conditional ) {
			$question['conditional_logic'] = array(
				array(
					array(
						'field'    => 'field_' . $k . '_wic_layout',
						'operator' => '==',
						'value'    => 'question',
					),
				),
			);
		}
		return array(
			array(
				'name'         => '_wic_layers',
				'label'        => __( 'Layers', 'wic-tp' ),
				'type'         => 'repeater',
				'layout'       => 'block',
				'button_label' => __( 'Add layer', 'wic-tp' ),
				'instructions' => __( 'Buttons on the slide that reveal more. A layer without button text is dropped.', 'wic-tp' ),
				'sub_fields'   => array(
					array(
						'name'  => 'label',
						'label' => __( 'Button text', 'wic-tp' ),
						'type'  => 'text',
					),
					self::textarea( 'content', __( 'What the layer reveals', 'wic-tp' ), 3 ),
				),
			),
			$question,
		);
	}

	/** JSON ↔ rows for layers and question, for a group with key $k. */
	public static function content_bridges( $k, $notify ) {
		$lk = 'field_' . $k . '_wic_layers';
		WIC_ACF::json_bridge(
			$lk,
			'_wic_layers',
			function ( $layers ) use ( $lk ) {
				$rows = array();
				foreach ( is_array( $layers ) ? $layers : array() as $l ) {
					if ( is_array( $l ) ) {
						$rows[] = array(
							$lk . '_label'   => isset( $l['label'] ) ? (string) $l['label'] : '',
							$lk . '_content' => isset( $l['content'] ) ? (string) $l['content'] : '',
						);
					}
				}
				return $rows;
			},
			function ( $posted ) use ( $lk ) {
				// Same cleaning as the portal editor: an empty label drops the row.
				$layers = array();
				foreach ( is_array( $posted ) ? $posted : array() as $r ) {
					$label = is_array( $r ) ? sanitize_text_field( (string) ( $r[ $lk . '_label' ] ?? '' ) ) : '';
					if ( '' === $label ) {
						continue;
					}
					$layers[] = array(
						'label'   => $label,
						'content' => wp_kses_post( (string) ( $r[ $lk . '_content' ] ?? '' ) ),
					);
				}
				return $layers;
			}
		);

		WIC_ACF::json_bridge(
			'field_' . $k . '_wic_question',
			'_wic_question',
			function ( $q ) use ( $k ) {
				return self::question_rows( $k, $q );
			},
			function ( $posted, $post_id ) use ( $k, $notify ) {
				return self::question_from_rows( $k, $posted, $post_id, $notify );
			}
		);
	}

	/** Stored question → one flexible-content row. */
	private static function question_rows( $k, $q ) {
		if ( ! is_array( $q ) || empty( $q['type'] ) || ! in_array( $q['type'], WIC_Content::QUESTION_TYPES, true ) ) {
			return array();
		}
		$t   = $q['type'];
		$f   = 'field_' . $k . '_' . $t . '_';
		$s   = function ( $key ) use ( $q ) {
			return isset( $q[ $key ] ) && is_scalar( $q[ $key ] ) ? (string) $q[ $key ] : '';
		};
		$row = array(
			'acf_fc_layout'          => $t,
			$f . 'prompt'             => $s( 'prompt' ),
			$f . 'hint'               => $s( 'hint' ),
			$f . 'feedback_correct'   => $s( 'feedback_correct' ),
			$f . 'feedback_incorrect' => $s( 'feedback_incorrect' ),
			$f . 'points'             => isset( $q['points'] ) ? (int) $q['points'] : 10,
			$f . 'attempts'           => isset( $q['attempts'] ) ? (int) $q['attempts'] : 2,
			$f . 'explain_slide'      => ! empty( $q['explain_slide'] ) ? (int) $q['explain_slide'] : '',
		);
		$opts = isset( $q['options'] ) && is_array( $q['options'] ) ? array_values( $q['options'] ) : array();
		if ( 'mc' === $t || 'mr' === $t ) {
			$row[ $f . 'options' ] = array();
			foreach ( $opts as $o ) {
				$row[ $f . 'options' ][] = array(
					$f . 'options_text'     => isset( $o['text'] ) ? (string) $o['text'] : '',
					$f . 'options_correct'  => empty( $o['correct'] ) ? 0 : 1,
					$f . 'options_feedback' => isset( $o['feedback'] ) ? (string) $o['feedback'] : '',
				);
			}
		} elseif ( 'tf' === $t ) {
			$row[ $f . 'answer' ]         = isset( $q['answer'] ) ? ( empty( $q['answer'] ) ? 0 : 1 ) : ( empty( $opts[0]['correct'] ) ? 0 : 1 );
			$row[ $f . 'feedback_true' ]  = isset( $opts[0]['feedback'] ) ? (string) $opts[0]['feedback'] : '';
			$row[ $f . 'feedback_false' ] = isset( $opts[1]['feedback'] ) ? (string) $opts[1]['feedback'] : '';
		} elseif ( 'sort' === $t ) {
			$cats                     = isset( $q['categories'] ) && is_array( $q['categories'] ) ? array_values( $q['categories'] ) : array();
			$row[ $f . 'categories' ] = array();
			foreach ( $cats as $c ) {
				$row[ $f . 'categories' ][] = array( $f . 'categories_name' => (string) $c );
			}
			$row[ $f . 'items' ] = array();
			foreach ( isset( $q['items'] ) && is_array( $q['items'] ) ? $q['items'] : array() as $it ) {
				$ci                    = isset( $it['category'] ) ? (int) $it['category'] : 0;
				$row[ $f . 'items' ][] = array(
					$f . 'items_text'     => isset( $it['text'] ) ? (string) $it['text'] : '',
					$f . 'items_category' => isset( $cats[ $ci ] ) ? (string) $cats[ $ci ] : (string) $ci,
				);
			}
		} elseif ( 'match' === $t ) {
			$row[ $f . 'pairs' ] = array();
			foreach ( isset( $q['pairs'] ) && is_array( $q['pairs'] ) ? $q['pairs'] : array() as $p ) {
				$row[ $f . 'pairs' ][] = array(
					$f . 'pairs_left'  => isset( $p['left'] ) ? (string) $p['left'] : '',
					$f . 'pairs_right' => isset( $p['right'] ) ? (string) $p['right'] : '',
				);
			}
		}
		return array( $row );
	}

	/**
	 * The flexible-content row as posted → the question array, through the portal editor's
	 * builder (same cleaning, defaults and warnings). Incomplete questions are still saved,
	 * as the old JSON box did, with the builder's warnings shown as a notice.
	 */
	private static function question_from_rows( $k, $posted, $post_id, $notify ) {
		$row = null;
		foreach ( is_array( $posted ) ? $posted : array() as $r ) {
			if ( is_array( $r ) && ! empty( $r['acf_fc_layout'] ) ) {
				$row = $r;
				break;
			}
		}
		if ( ! $row || ! in_array( $row['acf_fc_layout'], WIC_Content::QUESTION_TYPES, true ) || ! class_exists( 'WIC_Authoring' ) ) {
			return '';
		}
		$t    = $row['acf_fc_layout'];
		$f    = 'field_' . $k . '_' . $t . '_';
		$g    = function ( $name ) use ( $row, $f ) {
			return isset( $row[ $f . $name ] ) ? $row[ $f . $name ] : '';
		};
		$rows = function ( $name ) use ( $g ) {
			return array_values( array_filter( (array) $g( $name ), 'is_array' ) );
		};
		$in   = array(
			'type'               => $t,
			'prompt'             => (string) $g( 'prompt' ),
			'hint'               => (string) $g( 'hint' ),
			'feedback_correct'   => (string) $g( 'feedback_correct' ),
			'feedback_incorrect' => (string) $g( 'feedback_incorrect' ),
			'points'             => (string) $g( 'points' ),
			'attempts'           => (string) $g( 'attempts' ),
			'explain_slide'      => (string) $g( 'explain_slide' ),
		);
		if ( 'mc' === $t || 'mr' === $t ) {
			$in['options'] = array();
			foreach ( $rows( 'options' ) as $o ) {
				$in['options'][] = array(
					'text'     => (string) ( $o[ $f . 'options_text' ] ?? '' ),
					'correct'  => ! empty( $o[ $f . 'options_correct' ] ),
					'feedback' => (string) ( $o[ $f . 'options_feedback' ] ?? '' ),
				);
			}
		} elseif ( 'tf' === $t ) {
			$in['answer'] = ! empty( $g( 'answer' ) );
		} elseif ( 'sort' === $t ) {
			$in['categories'] = implode( "\n", array_map( 'strval', wp_list_pluck( $rows( 'categories' ), $f . 'categories_name' ) ) );
			$in['items']      = array();
			foreach ( $rows( 'items' ) as $it ) {
				$in['items'][] = array(
					'text'     => (string) ( $it[ $f . 'items_text' ] ?? '' ),
					'category' => (string) ( $it[ $f . 'items_category' ] ?? '' ),
				);
			}
		} elseif ( 'match' === $t ) {
			$in['pairs'] = array();
			foreach ( $rows( 'pairs' ) as $p ) {
				$in['pairs'][] = array(
					'left'  => (string) ( $p[ $f . 'pairs_left' ] ?? '' ),
					'right' => (string) ( $p[ $f . 'pairs_right' ] ?? '' ),
				);
			}
		}
		$existing = json_decode( (string) get_post_meta( $post_id, '_wic_question', true ), true );
		// build_question() unslashes, as it reads $_POST; the bridge has already unslashed.
		list( $q, $problems ) = WIC_Authoring::build_question( wp_slash( $in ), $existing );

		// True/false with feedback per answer is stored with its two options, which WIC_Content::question() then uses as they are.
		if ( 'tf' === $t ) {
			$ft   = trim( wp_kses_post( (string) $g( 'feedback_true' ) ) );
			$ff   = trim( wp_kses_post( (string) $g( 'feedback_false' ) ) );
			$prev = is_array( $existing ) && 'tf' === ( $existing['type'] ?? '' ) && ! empty( $existing['options'] ) ? array_values( $existing['options'] ) : array();
			if ( '' !== $ft || '' !== $ff || $prev ) {
				$opts = array(
					array(
						'text'    => isset( $prev[0]['text'] ) ? $prev[0]['text'] : __( 'True', 'wic-tp' ),
						'correct' => $q['answer'],
					),
					array(
						'text'    => isset( $prev[1]['text'] ) ? $prev[1]['text'] : __( 'False', 'wic-tp' ),
						'correct' => ! $q['answer'],
					),
				);
				if ( '' !== $ft ) {
					$opts[0]['feedback'] = $ft;
				}
				if ( '' !== $ff ) {
					$opts[1]['feedback'] = $ff;
				}
				$q['options'] = $opts;
			}
		}
		if ( $problems && $notify ) {
			WIC_ACF_Content::notice( implode( ' ', array_merge( array( __( 'The question is not complete yet:', 'wic-tp' ) ), $problems ) ) );
		}
		return $q;
	}

	/* ------------------------------------------------------------- groups */

	public static function register() {
		if ( ! WIC_ACF::active() ) {
			return;
		}
		self::slide_group();
		if ( class_exists( 'WIC_I18n' ) ) {
			self::i18n_group();
		}
		if ( class_exists( 'WIC_Slide_Templates' ) ) {
			self::template_group();
		}
	}

	private static function layout_choices() {
		$out = array();
		foreach ( WIC_Content::layouts() as $l ) {
			$out[ $l ] = ucfirst( $l );
		}
		return $out;
	}

	public static function clean_layout( $v ) {
		$v = sanitize_key( (string) $v );
		return in_array( $v, WIC_Content::layouts(), true ) ? $v : 'text';
	}

	private static function slide_group() {
		$k = 'wic_slide';
		WIC_ACF::group(
			$k,
			__( 'Slide settings', 'wic-tp' ),
			array_merge(
				array(
					WIC_ACF_Content::parent_field( $k, 'wic_module', __( 'Module', 'wic-tp' ) ),
					array(
						'name'          => '_wic_layout',
						'label'         => __( 'Layout', 'wic-tp' ),
						'type'          => 'select',
						'choices'       => self::layout_choices(),
						'default_value' => 'text',
						'wrapper'       => array( 'width' => '30' ),
					),
					array(
						'name'    => '_wic_image_url',
						'label'   => __( 'Image URL', 'wic-tp' ),
						'type'    => 'text',
						'wrapper' => array( 'width' => '70' ),
					),
					array(
						'name'         => '_wic_image_alt',
						'label'        => __( 'Image alt text', 'wic-tp' ),
						'type'         => 'text',
						'instructions' => __( 'Required when there is an image. Empty or filename-shaped alt text blocks publishing.', 'wic-tp' ),
					),
					array(
						'name'         => '_wic_audio_url',
						'label'        => __( 'Narration audio URL', 'wic-tp' ),
						'type'         => 'text',
						'instructions' => __( 'Generated or recorded — the slide does not care which.', 'wic-tp' ),
						'wrapper'      => array( 'width' => '70' ),
					),
					array(
						'name'        => '_wic_seconds',
						'label'       => __( 'Narration length (seconds)', 'wic-tp' ),
						'type'        => 'number',
						'min'         => 0,
						'placeholder' => '45',
						'wrapper'     => array( 'width' => '30' ),
					),
					self::textarea( '_wic_script', __( 'Narration script / transcript', 'wic-tp' ), 5, array( 'instructions' => __( 'One field feeds the audio, the transcript panel and captions.', 'wic-tp' ) ) ),
				),
				self::content_fields( $k, __( 'Question', 'wic-tp' ) )
			),
			WIC_ACF::on_type( 'wic_slide' ),
			array(
				'position'   => 'acf_after_title',
				'menu_order' => 0,
			)
		);
		$f = 'field_' . $k . '_';
		WIC_ACF_Content::clean( $f . 'wic_layout', array( __CLASS__, 'clean_layout' ) );
		WIC_ACF_Content::clean( $f . 'wic_image_url', 'url' );
		WIC_ACF_Content::clean( $f . 'wic_image_alt', 'text' );
		WIC_ACF_Content::clean( $f . 'wic_audio_url', 'url' );
		WIC_ACF_Content::clean( $f . 'wic_seconds', 'int' );
		WIC_ACF_Content::clean( $f . 'wic_script', 'textarea' );
		self::content_bridges( $k, true );
		// "If wrong, review slide": offer the slides of this course only.
		foreach ( array_keys( self::type_labels() ) as $t ) {
			add_filter(
				'acf/fields/post_object/query/key=' . $f . $t . '_explain_slide',
				function ( $args, $field, $post_id ) {
					$module = is_numeric( $post_id ) ? (int) get_post_field( 'post_parent', (int) $post_id ) : 0;
					$course = $module ? (int) get_post_field( 'post_parent', $module ) : 0;
					if ( $course ) {
						$mods                   = get_posts( array( 'post_type' => 'wic_module', 'post_parent' => $course, 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids' ) );
						$args['post_parent__in'] = $mods ? $mods : array( 0 );
					}
					return $args;
				},
				10,
				3
			);
		}
	}

	private static function template_group() {
		$k = 'wic_tpl';
		WIC_ACF::group(
			$k,
			__( 'Template settings', 'wic-tp' ),
			array_merge(
				array(
					array(
						'name'          => '_wic_layout',
						'label'         => __( 'Layout', 'wic-tp' ),
						'type'          => 'select',
						'choices'       => self::layout_choices(),
						'default_value' => 'text',
						'instructions'  => __( 'The body above becomes the new slide\'s text. Keep templates free of real content — they are starting points.', 'wic-tp' ),
					),
				),
				self::content_fields( $k, __( 'Question skeleton', 'wic-tp' ), false )
			),
			WIC_ACF::on_type( WIC_Slide_Templates::TYPE ),
			array( 'position' => 'acf_after_title' )
		);
		WIC_ACF_Content::clean( 'field_' . $k . '_wic_layout', array( __CLASS__, 'clean_layout' ) );
		self::content_bridges( $k, false );
	}

	/* ---------------------------------------- video, captions, languages */

	/** The in-browser recorder markup WIC_I18n::admin_script() wires up (target = input id). */
	private static function recorder( $target_id ) {
		echo '<span class="wic-rec" data-target="' . esc_attr( $target_id ) . '">'
			. '<button type="button" class="button wic-rec-start">' . esc_html__( 'Record', 'wic-tp' ) . '</button> '
			. '<button type="button" class="button wic-rec-stop" disabled>' . esc_html__( 'Stop', 'wic-tp' ) . '</button> '
			. '<audio class="wic-rec-preview" controls hidden></audio> '
			. '<button type="button" class="button button-primary wic-rec-use" hidden>' . esc_html__( 'Use this recording', 'wic-tp' ) . '</button> '
			. '<span class="wic-rec-status" role="status" aria-live="polite"></span></span>';
	}

	/** "Draft captions from the script" button: fills the VTT field from the script field. */
	private static function vtt_button( $script_id, $vtt_id, $label ) {
		$p = WIC_ACF_Content::post();
		echo '<p><button type="button" class="button wic-vtt-draft" data-script="#' . esc_attr( $script_id ) . '" data-target="#' . esc_attr( $vtt_id ) . '" data-seconds="' . (int) ( $p ? WIC_Content::slide_seconds( $p->ID ) : 45 ) . '">' . esc_html( $label ) . '</button> '
			. '<span class="description">' . esc_html__( 'Timings are spread over the narration length; check them against the video before publishing.', 'wic-tp' ) . '</span></p>';
	}

	private static function i18n_group() {
		$k       = 'wic_i18n';
		$langs   = WIC_I18n::languages();
		$default = WIC_I18n::default_lang();
		$tk      = 'field_' . $k . '_wic_i18n';
		$fields  = array(
			array(
				'name'         => '_wic_video_url',
				'label'        => __( 'Video URL', 'wic-tp' ),
				'type'         => 'text',
				'instructions' => __( 'Any slide can carry a video; choose the Video layout for a slide that is mainly a video, such as a short refresher clip.', 'wic-tp' ),
			),
			array(
				'name'  => '_wic_video_poster',
				'label' => __( 'Poster image URL', 'wic-tp' ),
				'type'  => 'text',
			),
			self::textarea( '_wic_vtt', __( 'Captions (WebVTT)', 'wic-tp' ), 5, array( 'wrapper' => array( 'class' => 'code' ) ) ),
			array(
				'name'         => 'wic_record',
				/* translators: %s: language name */
				'label'        => sprintf( __( 'Record narration (%s)', 'wic-tp' ), $langs[ $default ] ),
				'type'         => 'message',
				'message'      => '',
				'instructions' => __( 'Records in the browser, uploads to the media library and fills in the narration audio URL above. Save the slide afterwards.', 'wic-tp' ),
			),
		);
		$subs = array();
		foreach ( $langs as $code => $label ) {
			if ( $code === $default ) {
				continue;
			}
			$subs[] = array(
				'name'       => $code,
				'label'      => $label,
				'type'       => 'group',
				'layout'     => 'block',
				'sub_fields' => array(
					array(
						'name'  => 'title',
						'label' => __( 'Title', 'wic-tp' ),
						'type'  => 'text',
					),
					self::textarea( 'html', __( 'Slide text', 'wic-tp' ), 5 ),
					self::textarea( 'script', __( 'Narration script / transcript', 'wic-tp' ), 4 ),
					array(
						'name'  => 'audio',
						'label' => __( 'Narration audio URL', 'wic-tp' ),
						'type'  => 'text',
					),
					self::textarea( 'vtt', __( 'Video captions (WebVTT)', 'wic-tp' ), 4 ),
					array(
						'name'         => 'alt_audio',
						'label'        => __( 'Second audio track for the video', 'wic-tp' ),
						'type'         => 'text',
						'instructions' => __( 'For a video with a voice: a dubbed audio file played in step with the (muted) video.', 'wic-tp' ),
					),
					self::textarea( 'question', __( 'Question wording (JSON)', 'wic-tp' ), 4, array( 'instructions' => __( 'Wording only, in the same order as the original — which answer is correct always comes from the original. Keys: prompt, hint, options (list of texts), feedback (list, per option), feedback_correct, feedback_incorrect, categories, items, pairs ([{"left","right"}]).', 'wic-tp' ) ) ),
					array(
						'name'    => 'reviewed',
						'label'   => __( 'Review', 'wic-tp' ),
						'type'    => 'true_false',
						'message' => __( 'I have checked this translation against the current wording', 'wic-tp' ),
					),
				),
			);
		}
		$fields[] = $subs
			? array(
				'name'       => '_wic_i18n',
				'label'      => __( 'Translations', 'wic-tp' ),
				'type'       => 'group',
				'layout'     => 'block',
				'sub_fields' => $subs,
			)
			: array(
				'name'    => 'wic_one_language',
				'label'   => __( 'Translations', 'wic-tp' ),
				'type'    => 'message',
				'message' => __( 'Only one course language is set up. Add more under WIC Platform → Agency settings → Course languages.', 'wic-tp' ),
			);

		WIC_ACF::group( $k, __( 'Video, captions, narration and languages', 'wic-tp' ), $fields, WIC_ACF::on_type( 'wic_slide' ), array( 'menu_order' => 10 ) );

		$f = 'field_' . $k . '_';
		WIC_ACF_Content::clean( $f . 'wic_video_url', 'url' );
		WIC_ACF_Content::clean( $f . 'wic_video_poster', 'url' );
		WIC_ACF_Content::clean( $f . 'wic_vtt', 'textarea' );

		$script_id = 'acf-field_wic_slide_wic_script';
		WIC_ACF_Content::prepare(
			$f . 'wic_vtt',
			function ( $field ) use ( $langs, $default ) {
				$p = WIC_ACF_Content::post();
				/* translators: %s: language name */
				$field['label']        = sprintf( __( 'Captions (WebVTT, %s)', 'wic-tp' ), $langs[ $default ] );
				$field['instructions'] = $p ? WIC_I18n::caption_state_text( $p->ID, $default ) : '';
				return $field;
			}
		);
		WIC_ACF_Content::after(
			$f . 'wic_vtt',
			function () use ( $script_id, $f ) {
				self::vtt_button( $script_id, 'acf-' . $f . 'wic_vtt', __( 'Draft captions from the narration script', 'wic-tp' ) );
			}
		);
		WIC_ACF_Content::after(
			$f . 'wic_record',
			function () {
				self::recorder( 'acf-field_wic_slide_wic_audio_url' );
			}
		);

		if ( ! $subs ) {
			return;
		}
		foreach ( $langs as $code => $label ) {
			if ( $code === $default ) {
				continue;
			}
			$lk  = $tk . '_' . $code;
			$ids = 'acf-' . $tk . '-' . $lk . '-' . $lk . '_';
			// The language heading says whether the translation is current.
			WIC_ACF_Content::prepare(
				$lk,
				function ( $field ) use ( $code, $langs, $default ) {
					$p = WIC_ACF_Content::post();
					$t = $p ? WIC_I18n::get( $p->ID ) : array();
					$t = isset( $t[ $code ] ) && is_array( $t[ $code ] ) ? $t[ $code ] : array();
					if ( ! empty( $t['needs_review'] ) ) {
						/* translators: 1: default language name, 2: date */
						$field['instructions'] = sprintf( __( 'Needs review: the %1$s wording changed on %2$s', 'wic-tp' ), $langs[ $default ], wic_format_date( $t['needs_review'] ) );
					} elseif ( array_filter( array_intersect_key( $t, array_flip( array( 'title', 'html', 'script', 'audio', 'vtt', 'question' ) ) ) ) ) {
						$field['instructions'] = __( 'Up to date', 'wic-tp' );
					} else {
						$field['instructions'] = __( 'Not translated', 'wic-tp' );
					}
					return $field;
				}
			);
			WIC_ACF_Content::prepare(
				$lk . '_vtt',
				function ( $field ) use ( $code ) {
					$p                     = WIC_ACF_Content::post();
					$field['instructions'] = $p ? WIC_I18n::caption_state_text( $p->ID, $code ) : '';
					return $field;
				}
			);
			WIC_ACF_Content::after(
				$lk . '_vtt',
				function () use ( $ids ) {
					self::vtt_button( $ids . 'script', $ids . 'vtt', __( 'Draft captions from this script', 'wic-tp' ) );
				}
			);
			WIC_ACF_Content::after(
				$lk . '_audio',
				function () use ( $ids ) {
					echo '<p>';
					self::recorder( $ids . 'audio' );
					echo '</p>';
				}
			);
			// "Reviewed" is only offered while the translation is flagged, as before.
			WIC_ACF_Content::prepare(
				$lk . '_reviewed',
				function ( $field ) use ( $code ) {
					$p     = WIC_ACF_Content::post();
					$flags = $p ? WIC_I18n::needs_review( $p->ID ) : array();
					if ( empty( $flags[ $code ] ) ) {
						return false;
					}
					$field['value'] = 0;
					return $field;
				}
			);
			add_filter(
				'acf/validate_value/key=' . $lk . '_question',
				function ( $valid, $value ) use ( $label ) {
					if ( true === $valid && '' !== trim( (string) $value ) && null === json_decode( trim( (string) $value ), true ) ) {
						/* translators: %s: language name */
						return sprintf( __( 'The %s question wording is not valid JSON and was not saved.', 'wic-tp' ), $label );
					}
					return $valid;
				},
				10,
				2
			);
		}

		WIC_ACF::json_bridge(
			$tk,
			'_wic_i18n',
			function ( $data ) use ( $langs, $default, $tk ) {
				$data = is_array( $data ) ? $data : array();
				$out  = array();
				foreach ( $langs as $code => $label ) {
					if ( $code === $default ) {
						continue;
					}
					$lk  = $tk . '_' . $code;
					$t   = isset( $data[ $code ] ) && is_array( $data[ $code ] ) ? $data[ $code ] : array();
					$row = array();
					foreach ( array( 'title', 'html', 'script', 'audio', 'vtt', 'alt_audio', 'question' ) as $s ) {
						$row[ $lk . '_' . $s ] = isset( $t[ $s ] ) && is_scalar( $t[ $s ] ) ? (string) $t[ $s ] : '';
					}
					$row[ $lk . '_reviewed' ] = 0;
					$out[ $lk ]               = $row;
				}
				return $out;
			},
			function ( $posted, $post_id ) use ( $langs, $default, $tk ) {
				$in = array();
				foreach ( $langs as $code => $label ) {
					$lk = $tk . '_' . $code;
					if ( $code === $default || ! isset( $posted[ $lk ] ) || ! is_array( $posted[ $lk ] ) ) {
						continue;
					}
					$t = array();
					foreach ( array( 'title', 'html', 'script', 'audio', 'vtt', 'alt_audio', 'question' ) as $s ) {
						$t[ $s ] = isset( $posted[ $lk ][ $lk . '_' . $s ] ) ? (string) $posted[ $lk ][ $lk . '_' . $s ] : '';
					}
					$t['reviewed'] = ! empty( $posted[ $lk ][ $lk . '_reviewed' ] );
					$in[ $code ]   = $t;
				}
				$merged              = WIC_I18n::merge_translations( $post_id, $in );
				self::$just_reviewed = $merged[1];
				return $merged[0];
			}
		);
	}
}

add_action( 'wic_init', array( 'WIC_ACF_Slide', 'init' ) );
add_action( 'acf/include_fields', array( 'WIC_ACF_Slide', 'register' ) );

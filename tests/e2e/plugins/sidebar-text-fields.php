<?php
/**
 * Plugin Name: RTC Test Plugin, Sidebar Text Fields
 * Description: Fixture for testing by hand and for the browser tests: text fields outside the post content that two people edit together. It adds four post meta fields to the post's own settings panel and to a sidebar of its own. Three of them merge letter by letter and one is replaced as a whole. The sidebar also has a field of its own for the excerpt.
 * Version: 0.0.0-fixture
 * Author: Real-Time Collaboration e2e fixtures
 * License: GPL-2.0-or-later
 *
 * @package WPRealTimeCollaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * What a plugin does to make a text field of its own merge:
 *
 * 1. Register the meta key for the REST API, as a single string.
 * 2. Name it in the `wp_rtc_text_fields` filter, as `meta.<key>`.
 * 3. Mark the element that edits it with `data-wp-rtc-field="meta.<key>"`,
 *    so each person sees the avatar of the others who are in it, and
 *    keeps their own caret at its letter when someone else types in front
 *    of it. The mark can be on the `input` (the subtitle, the summary) or
 *    on a box around it (the tagline).
 *
 * The note skips step 2. It still syncs, as one whole value: a second
 * change made at the same time goes to "Changes to review".
 */

/** Merges. Edited in a one-line field. */
const WP_RTC_FIXTURE_SUBTITLE = 'rtc_fixture_subtitle';

/** Merges. Edited in a field of several lines. */
const WP_RTC_FIXTURE_SUMMARY = 'rtc_fixture_summary';

/** Merges. The mark is on the box around its field. */
const WP_RTC_FIXTURE_TAGLINE = 'rtc_fixture_tagline';

/** Does not merge: it is not named in the filter. */
const WP_RTC_FIXTURE_NOTE = 'rtc_fixture_note';

add_action(
	'init',
	static function () {
		$keys = array(
			WP_RTC_FIXTURE_SUBTITLE,
			WP_RTC_FIXTURE_SUMMARY,
			WP_RTC_FIXTURE_TAGLINE,
			WP_RTC_FIXTURE_NOTE,
		);

		foreach ( $keys as $key ) {
			register_post_meta(
				'post',
				$key,
				array(
					'type'              => 'string',
					'single'            => true,
					'default'           => '',
					'show_in_rest'      => true,
					'sanitize_callback' => 'sanitize_textarea_field',
					'auth_callback'     => static function () {
						return current_user_can( 'edit_posts' );
					},
				)
			);
		}
	}
);

add_filter(
	'wp_rtc_text_fields',
	static function ( $fields, $post ) {
		if ( 'post' === $post->post_type ) {
			$fields[ 'meta.' . WP_RTC_FIXTURE_SUBTITLE ] = 'plain';
			$fields[ 'meta.' . WP_RTC_FIXTURE_SUMMARY ]  = 'plain';
			$fields[ 'meta.' . WP_RTC_FIXTURE_TAGLINE ]  = 'plain';
		}

		return $fields;
	},
	10,
	2
);

add_action(
	'enqueue_block_editor_assets',
	static function () {
		$screen = get_current_screen();

		if ( ! $screen || 'post' !== $screen->post_type ) {
			return;
		}

		$keys = wp_json_encode(
			array(
				'subtitle' => WP_RTC_FIXTURE_SUBTITLE,
				'summary'  => WP_RTC_FIXTURE_SUMMARY,
				'tagline'  => WP_RTC_FIXTURE_TAGLINE,
				'note'     => WP_RTC_FIXTURE_NOTE,
			)
		);

		$script = <<<JS
( function ( wp ) {
	var KEYS = {$keys};
	var el = wp.element.createElement;
	var TextControl = wp.components.TextControl;
	var TextareaControl = wp.components.TextareaControl;
	var PanelBody = wp.components.PanelBody;

	// The post's meta, and a way to change one key of it.
	function useMeta() {
		var meta = wp.data.useSelect( function ( select ) {
			return select( 'core/editor' ).getEditedPostAttribute( 'meta' ) || {};
		}, [] );
		var editPost = wp.data.useDispatch( 'core/editor' ).editPost;

		return [
			meta,
			function ( key, value ) {
				var change = {};

				change[ key ] = value;
				editPost( { meta: change } );
			},
		];
	}

	// One meta field. The data attribute says which post field the
	// element edits. It is the whole opt-in on the page, and it can be on
	// the field itself or on a box around it.
	function MetaField( props ) {
		var state = useMeta();
		var Control = TextControl;
		var controlProps = {
			label: props.label,
			help: props.help,
			value: state[ 0 ][ props.metaKey ] || '',
			onChange: function ( value ) {
				state[ 1 ]( props.metaKey, value );
			},
			className: 'rtc-fixture-' + props.name + '-' + props.place,
			__nextHasNoMarginBottom: true,
			__next40pxDefaultSize: true,
		};

		if ( props.multiline ) {
			Control = TextareaControl;
		}

		if ( props.markedBox ) {
			return el(
				'div',
				{ 'data-wp-rtc-field': 'meta.' + props.metaKey },
				el( Control, controlProps )
			);
		}

		controlProps[ 'data-wp-rtc-field' ] = 'meta.' + props.metaKey;

		return el( Control, controlProps );
	}

	function Fields( props ) {
		return el(
			wp.element.Fragment,
			null,
			el( MetaField, {
				name: 'subtitle',
				place: props.place,
				metaKey: KEYS.subtitle,
				label: 'Subtitle',
				help: 'Merges letter by letter.',
			} ),
			el( 'div', { style: { height: 16 } } ),
			el( MetaField, {
				name: 'summary',
				place: props.place,
				metaKey: KEYS.summary,
				label: 'Summary',
				help: 'Merges letter by letter. Several lines.',
				multiline: true,
			} ),
			el( 'div', { style: { height: 16 } } ),
			el( MetaField, {
				name: 'tagline',
				place: props.place,
				metaKey: KEYS.tagline,
				label: 'Tagline',
				help: 'Merges letter by letter. The box around it is marked.',
				markedBox: true,
			} ),
			el( 'div', { style: { height: 16 } } ),
			el( MetaField, {
				name: 'note',
				place: props.place,
				metaKey: KEYS.note,
				label: 'Note',
				help: 'Not opted in: replaced as a whole.',
			} )
		);
	}

	// The excerpt once more, in a field of the plugin's own.
	function LiveExcerpt() {
		var excerpt = wp.data.useSelect( function ( select ) {
			return select( 'core/editor' ).getEditedPostAttribute( 'excerpt' ) || '';
		}, [] );
		var editPost = wp.data.useDispatch( 'core/editor' ).editPost;

		return el( TextareaControl, {
			label: 'Excerpt',
			help: 'The post excerpt, in a field of the plugin.',
			value: excerpt,
			onChange: function ( value ) {
				editPost( { excerpt: value } );
			},
			className: 'rtc-fixture-excerpt-sidebar',
			'data-wp-rtc-field': 'excerpt',
			__nextHasNoMarginBottom: true,
		} );
	}

	wp.plugins.registerPlugin( 'rtc-fixture-text-fields', {
		render: function () {
			return el(
				wp.element.Fragment,
				null,
				// In the post's own settings.
				el(
					wp.editor.PluginDocumentSettingPanel,
					{
						name: 'rtc-fixture-text-fields',
						title: 'RTC text fields',
						className: 'rtc-fixture-panel',
					},
					el( Fields, { place: 'panel' } )
				),
				// In a sidebar of the plugin's own.
				el(
					wp.editor.PluginSidebarMoreMenuItem,
					{ target: 'rtc-fixture-sidebar' },
					'RTC fields sidebar'
				),
				el(
					wp.editor.PluginSidebar,
					{
						name: 'rtc-fixture-sidebar',
						title: 'RTC fields sidebar',
						icon: 'edit',
					},
					el(
						PanelBody,
						{ title: 'Post meta', initialOpen: true },
						el( Fields, { place: 'sidebar' } )
					),
					el(
						PanelBody,
						{ title: 'Excerpt', initialOpen: true },
						el( LiveExcerpt )
					)
				)
			);
		},
	} );
} )( window.wp );
JS;

		wp_register_script(
			'wp-rtc-fixture-text-fields',
			false,
			array( 'wp-components', 'wp-data', 'wp-editor', 'wp-element', 'wp-plugins' ),
			'0.0.0-fixture',
			true
		);
		wp_enqueue_script( 'wp-rtc-fixture-text-fields' );
		wp_add_inline_script( 'wp-rtc-fixture-text-fields', $script );
	}
);

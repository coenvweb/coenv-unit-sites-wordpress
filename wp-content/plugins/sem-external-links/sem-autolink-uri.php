<?php
/*
Module Name: Sem Autolink URI
Description: Automatically wraps unhyperlinked uri with html anchors.
Version: 2.7
Author: Denis de Bernardy & Mike Koepke
Author URI: https://www.semiologic.com
License: Dual licensed under the MIT and GPLv2 licenses
*/

/*
Terms of use
------------

This software is copyright Denis de Bernardy & Mike Koepke, and is distributed under the terms of the MIT and GPLv2 licenses.
**/

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


/**
 * autolink_uri
 *
 * @package Autolink URI
 **/

class sem_autolink_uri {
	/**
	 * Plugin instance.
	 *
	 * @see get_instance()
	 * @type object
	 */
	protected static $instance = NULL;

	/**
	 * URL to this plugin's directory.
	 *
	 * @type string
	 */
	public $plugin_url = '';

	/**
	 * Path to this plugin's directory.
	 *
	 * @type string
	 */
	public $plugin_path = '';

	/**
	 * Access this plugin’s working instance
	 *
	 * @wp-hook plugins_loaded
	 * @return  object of this class
	 */
	public static function get_instance()
	{
		NULL === self::$instance and self::$instance = new self;

		return self::$instance;
	}

	/**
	 * Constructor.
	 *
	 *
	 */

	public function __construct() {
		$this->plugin_url    = plugins_url( '/', __FILE__ );
		$this->plugin_path   = plugin_dir_path( __FILE__ );

		$this->init();
    }


	/**
	 * init()
	 *
	 * @return void
	 **/

	function init() {

		$opts = sem_external_links::get_options();

		// more stuff: register actions and filters
        // after shortcodes

        add_filter('the_content', array($this, 'filter'), 12);
        add_filter('the_excerpt', array($this, 'filter'), 12);
		if ( isset( $opts['text_widgets'] ) && $opts['text_widgets'] )
	        add_filter('widget_text', array($this, 'filter'), 12);
	}

    /**
	 * filter()
	 *
	 * @param string $text
	 * @return string $text
	 **/

	function filter($text) {

		if ( empty( $text ) || !is_string( $text ) )
			return $text;

		// Urls are looked for only in text between tags, never inside a tag or an
		// attribute value, and not in text inside a, script, style, object, code, pre or
		// textarea, before </head>, or inside [smart link] brackets.
		$segments = sem_external_links_html::scan( $text );
		$count = count( $segments );
		$skip = array( 'a' => true, 'script' => true, 'style' => true, 'object' => true,
			'code' => true, 'pre' => true, 'textarea' => true );

		$first = 0;
		for ( $i = 0; $i < $count; $i++ ) {
			if ( 'end' === $segments[$i]['type'] && 'head' === $segments[$i]['name'] ) {
				$first = $i + 1;
				break;
			}
		}

		$out = '';
		$depth = 0;
		for ( $i = 0; $i < $count; $i++ ) {
			$segment = $segments[$i];
			$html = substr( $text, $segment['offset'], $segment['length'] );

			if ( ( 'start' === $segment['type'] || 'end' === $segment['type'] ) && isset( $skip[$segment['name']] ) ) {
				if ( 'start' === $segment['type'] )
					$depth++;
				elseif ( $depth > 0 )
					$depth--;
			} elseif ( 'text' === $segment['type'] && 0 === $depth && $i >= $first ) {
				$html = $this->link_urls( $html );
			}

			$out .= $html;
		}

		return $out;
	} # filter()


	/**
	 * link_urls()
	 *
	 * Wraps the urls in one text segment with anchors, leaving [smart link] brackets alone.
	 *
	 * @param string $text
	 * @return string $text
	 **/

	function link_urls($text) {
		$parts = preg_split( '/(\[.+?\])/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $parts )
			return $text;

		for ( $k = 0; $k < count( $parts ); $k += 2 ) {
			$linked = preg_replace_callback("/
			((?<![\"'])                                     # don't look inside quotes
            (\b
            (						    # protocol or www.
				[a-z]{3,}:\/\/
			|
				www\.
			)
			(?:						    # domain
				[a-zA-Z0-9_\-]+
				(?:\.[a-zA-Z0-9_\-]+)*
			|
				localhost
			)
			(?:	                        # port
				 \:[0-9]+
			)?
			(?:						    # path (optional)
				[\/|\?][\wa-z0-9#!:\.\?\+=&%@$!'~\*,;\/\(\)\[\]\-]*
			)?
            )
            (?![\"']))
			/ix", array($this, 'url_callback'), $parts[$k]);
			if ( null !== $linked )
				$parts[$k] = $linked;
		}

		return implode( '', $parts );
	} # link_urls()
	
	
	/**
	 * url_callback()
	 *
	 * @param array $match
	 * @return string $text
	 **/

	function url_callback($match) {
		$url = $match[0];
		$href = $url;
		
		if ( strtolower($match[1]) === 'www.' )
			$href = 'http://' . $href;
		
		$href = esc_url($href);
		
		return '<a href="' . $href . '">' . esc_html($url) . '</a>';
	} # url_callback()

} # sem_autolink_uri

$sem_autolink_uri = sem_autolink_uri::get_instance();
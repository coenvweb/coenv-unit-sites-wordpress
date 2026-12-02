<?php
/**
 * sem_external_links_html
 *
 * A small HTML tokenizer shared by External Links and its autolink module.
 *
 * It splits markup into text, start tags, end tags and everything else (comments,
 * doctypes, processing instructions and the contents of raw text elements such as
 * script and style), following the HTML5 tokenizer's tag and attribute states, so that
 * an attribute value is never mistaken for markup and markup is never mistaken for an
 * attribute value. Callers edit only start tags it returns and only text segments it
 * returns, which is what keeps their output well formed.
 *
 * Written for PHP 5.2 and WordPress 2.8: static methods only, and esc_attr() is the
 * only WordPress function it calls.
 *
 * @package External Links
 **/

class sem_external_links_html {

	/**
	 * scan()
	 *
	 * Splits $html into consecutive segments. Concatenating the bytes of every segment, in
	 * order, gives $html back. Each segment is an array:
	 *
	 *   'type'   => 'text', 'start', 'end' or 'other'
	 *   'offset' => byte offset of the segment in $html
	 *   'length' => byte length of the segment
	 *   'name'   => lowercase tag name for 'start' and 'end', '' otherwise
	 *
	 * and, for 'start' segments only:
	 *
	 *   'attrs'    => list of attributes in source order, first occurrence of each name only
	 *                 (as HTML5 does). Each is array( 'name' => lowercase name,
	 *                 'value' => value exactly as written (quotes removed, entities not
	 *                 decoded, '' when there is no value), 'quote' => '"', "'" or '',
	 *                 'offset' => byte offset of the attribute in the tag,
	 *                 'length' => byte length of the whole name=value token )
	 *   'close_at' => byte offset in the tag of its closing '>', or of the '/' of a
	 *                 closing '/>', where new attributes can be inserted
	 *
	 * Text segments are maximal: a '<' that does not start a tag stays in the text. Input
	 * the tokenizer cannot finish (an unterminated tag, quote or comment) becomes one
	 * 'other' segment running to the end, so callers never edit it.
	 *
	 * @param string $html
	 * @return array $segments
	 **/

	static function scan( $html ) {
		$segments = array();
		$len = strlen( $html );
		$pos = 0;
		$text_start = 0;

		while ( $pos < $len ) {
			$lt = strpos( $html, '<', $pos );
			if ( false === $lt )
				break;

			$token = sem_external_links_html::token_at( $html, $lt, $len );
			if ( null === $token ) {
				$pos = $lt + 1;
				continue;
			}

			if ( $lt > $text_start )
				$segments[] = sem_external_links_html::segment( 'text', $text_start, $lt - $text_start, '' );
			$segments[] = $token;
			$pos = $token['offset'] + $token['length'];
			$text_start = $pos;

			if ( 'start' !== $token['type'] )
				continue;

			if ( 'plaintext' === $token['name'] ) {
				if ( $pos < $len )
					$segments[] = sem_external_links_html::segment( 'other', $pos, $len - $pos, '' );
				return $segments;
			}

			if ( !in_array( $token['name'], array( 'script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript' ) ) )
				continue;

			// raw text element: everything up to its own end tag is one 'other' segment
			$end = sem_external_links_html::find_end_tag( $html, $token['name'], $pos, $len );
			if ( false === $end ) {
				if ( $pos < $len )
					$segments[] = sem_external_links_html::segment( 'other', $pos, $len - $pos, '' );
				return $segments;
			}
			if ( $end > $pos )
				$segments[] = sem_external_links_html::segment( 'other', $pos, $end - $pos, '' );
			$pos = $end;
			$text_start = $end;
		}

		if ( $text_start < $len )
			$segments[] = sem_external_links_html::segment( 'text', $text_start, $len - $text_start, '' );

		return $segments;
	} # scan()


	/**
	 * rewrite_start_tag()
	 *
	 * Returns $tag with the attributes in $changes set. An attribute the tag already has
	 * is rewritten in place as name="value"; a missing one is added before the tag's
	 * closing '>' (or '/>'), in the order of $changes. Values are escaped with esc_attr(),
	 * which leaves existing character references alone.
	 *
	 * @param string $tag the start tag's bytes
	 * @param array $attrs the 'attrs' of its scan() segment
	 * @param int $close_at the 'close_at' of its scan() segment
	 * @param array $changes attribute name => new value
	 * @return string $tag
	 **/

	static function rewrite_start_tag( $tag, $attrs, $close_at, $changes ) {
		$present = array();
		foreach ( $attrs as $attr )
			$present[ $attr['name'] ] = true;

		$insert = '';
		foreach ( $changes as $name => $value ) {
			if ( !isset( $present[ $name ] ) )
				$insert .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}

		// close_at is after every attribute, so inserting there first leaves their offsets valid
		if ( '' !== $insert )
			$tag = substr_replace( $tag, $insert, $close_at, 0 );

		// rewrite from the last attribute to the first so earlier offsets stay valid
		for ( $i = count( $attrs ) - 1; $i >= 0; $i-- ) {
			$name = $attrs[ $i ]['name'];
			if ( isset( $changes[ $name ] ) )
				$tag = substr_replace( $tag, $name . '="' . esc_attr( $changes[ $name ] ) . '"', $attrs[ $i ]['offset'], $attrs[ $i ]['length'] );
		}

		return $tag;
	} # rewrite_start_tag()


	/**
	 * segment()
	 *
	 * @param string $type
	 * @param int $offset
	 * @param int $length
	 * @param string $name
	 * @return array $segment
	 **/

	static function segment( $type, $offset, $length, $name ) {
		return array(
			'type' => $type,
			'offset' => $offset,
			'length' => $length,
			'name' => $name,
			);
	} # segment()


	/**
	 * token_at()
	 *
	 * Reads the token that starts with the '<' at $lt, or returns null when that '<' is
	 * plain text (as HTML5 treats '< ', '<1', '<=' and a '<' at the very end).
	 *
	 * @param string $html
	 * @param int $lt
	 * @param int $len
	 * @return array|null $segment
	 **/

	static function token_at( $html, $lt, $len ) {
		if ( $lt + 1 >= $len )
			return null;

		$c = $html[ $lt + 1 ];

		if ( sem_external_links_html::is_letter( $c ) )
			return sem_external_links_html::read_tag( $html, $lt, $len, 'start' );

		if ( '/' === $c ) {
			if ( $lt + 2 >= $len )
				return null;
			if ( sem_external_links_html::is_letter( $html[ $lt + 2 ] ) )
				return sem_external_links_html::read_tag( $html, $lt, $len, 'end' );
			// '</>' is dropped by browsers, anything else is a bogus comment up to '>'
			return sem_external_links_html::read_until( $html, $lt, $len, '>', $lt + 2 );
		}

		if ( '!' === $c ) {
			if ( '<!--' === substr( $html, $lt, 4 ) ) {
				// '<!-->' and '<!--->' are complete (empty) comments in HTML5
				if ( '>' === substr( $html, $lt + 4, 1 ) )
					return sem_external_links_html::segment( 'other', $lt, 5, '' );
				if ( '->' === substr( $html, $lt + 4, 2 ) )
					return sem_external_links_html::segment( 'other', $lt, 6, '' );
				$end = strpos( $html, '-->', $lt + 4 );
				$bang = strpos( $html, '--!>', $lt + 4 );
				if ( false !== $bang && ( false === $end || $bang < $end ) )
					return sem_external_links_html::segment( 'other', $lt, $bang + 4 - $lt, '' );
				if ( false !== $end )
					return sem_external_links_html::segment( 'other', $lt, $end + 3 - $lt, '' );
				return sem_external_links_html::segment( 'other', $lt, $len - $lt, '' );
			}
			// doctype, CDATA outside foreign content and other '<!' markup: up to '>'
			return sem_external_links_html::read_until( $html, $lt, $len, '>', $lt + 2 );
		}

		if ( '?' === $c )
			return sem_external_links_html::read_until( $html, $lt, $len, '>', $lt + 2 );

		return null;
	} # token_at()


	/**
	 * read_until()
	 *
	 * An 'other' segment from $lt through the first $char at or after $from, or to the end
	 * when there is none.
	 *
	 * @param string $html
	 * @param int $lt
	 * @param int $len
	 * @param string $char
	 * @param int $from
	 * @return array $segment
	 **/

	static function read_until( $html, $lt, $len, $char, $from ) {
		$end = strpos( $html, $char, $from );
		if ( false === $end )
			return sem_external_links_html::segment( 'other', $lt, $len - $lt, '' );
		return sem_external_links_html::segment( 'other', $lt, $end + 1 - $lt, '' );
	} # read_until()


	/**
	 * read_tag()
	 *
	 * Reads a start or end tag beginning at $lt with the HTML5 tag name, attribute name and
	 * attribute value states. An end tag's attributes are read the same way (so a '>' inside
	 * their quotes does not end it) and then dropped, as HTML5 does.
	 *
	 * @param string $html
	 * @param int $lt
	 * @param int $len
	 * @param string $type 'start' or 'end'
	 * @return array $segment
	 **/

	static function read_tag( $html, $lt, $len, $type ) {
		$space = " \t\n\r\f";
		$p = ( 'end' === $type ) ? $lt + 2 : $lt + 1;

		$name_len = strcspn( $html, $space . '/>', $p );
		$name = strtolower( substr( $html, $p, $name_len ) );
		$p += $name_len;

		$attrs = array();
		$seen = array();

		while ( true ) {
			// before attribute name: skip spaces and stray '/'
			$p += strspn( $html, $space . '/', $p );
			if ( $p >= $len )
				return sem_external_links_html::segment( 'other', $lt, $len - $lt, '' );

			if ( '>' === $html[ $p ] )
				break;

			// attribute name; a leading '=' belongs to the name in HTML5
			$attr_start = $p;
			$attr_name_len = 1 + strcspn( $html, $space . '/>=', $p + 1 );
			$attr_name = strtolower( substr( $html, $p, $attr_name_len ) );
			$p += $attr_name_len;

			// after attribute name
			$p += strspn( $html, $space, $p );
			if ( $p >= $len )
				return sem_external_links_html::segment( 'other', $lt, $len - $lt, '' );

			$value = '';
			$quote = '';
			if ( '=' === $html[ $p ] ) {
				$p++;
				$p += strspn( $html, $space, $p );
				if ( $p >= $len )
					return sem_external_links_html::segment( 'other', $lt, $len - $lt, '' );

				$c = $html[ $p ];
				if ( '"' === $c || "'" === $c ) {
					$close = strpos( $html, $c, $p + 1 );
					if ( false === $close )
						return sem_external_links_html::segment( 'other', $lt, $len - $lt, '' );
					$quote = $c;
					$value = substr( $html, $p + 1, $close - $p - 1 );
					$p = $close + 1;
				} elseif ( '>' !== $c ) {
					$value_len = strcspn( $html, $space . '>', $p );
					$value = substr( $html, $p, $value_len );
					$p += $value_len;
				}
				$attr_len = $p - $attr_start;
			} else {
				// no value: the token is the name alone, even if spaces follow it
				$attr_len = $attr_name_len;
			}

			if ( !isset( $seen[ $attr_name ] ) ) {
				$seen[ $attr_name ] = true;
				$attrs[] = array(
					'name' => $attr_name,
					'value' => $value,
					'quote' => $quote,
					'offset' => $attr_start - $lt,
					'length' => $attr_len,
					);
			}
		}

		// $p is at the closing '>'
		$segment = sem_external_links_html::segment( $type, $lt, $p + 1 - $lt, $name );
		if ( 'start' === $type ) {
			$close_at = $p - $lt;
			// a '/' right before '>' that is not the end of an unquoted value marks '/>'
			if ( '/' === $html[ $p - 1 ] ) {
				$last = count( $attrs ) ? $attrs[ count( $attrs ) - 1 ] : null;
				if ( null === $last || '' !== $last['quote'] || '' === $last['value'] || $last['offset'] + $last['length'] < $close_at )
					$close_at--;
			}
			$segment['attrs'] = $attrs;
			$segment['close_at'] = $close_at;
		}

		return $segment;
	} # read_tag()


	/**
	 * find_end_tag()
	 *
	 * Offset of the end tag that closes raw text element $name, searching from $from, or
	 * false. Like HTML5, it needs '</', the name in any case, then a space, '/' or '>'.
	 *
	 * @param string $html
	 * @param string $name
	 * @param int $from
	 * @param int $len
	 * @return int|false $offset
	 **/

	static function find_end_tag( $html, $name, $from, $len ) {
		$needle = '</' . $name;
		$n = strlen( $needle );
		while ( false !== ( $at = stripos( $html, $needle, $from ) ) ) {
			if ( $at + $n >= $len )
				return false;
			if ( false !== strpos( " \t\n\r\f/>", $html[ $at + $n ] ) )
				return $at;
			$from = $at + 1;
		}
		return false;
	} # find_end_tag()


	/**
	 * is_letter()
	 *
	 * @param string $c one byte
	 * @return bool
	 **/

	static function is_letter( $c ) {
		return ( $c >= 'a' && $c <= 'z' ) || ( $c >= 'A' && $c <= 'Z' );
	} # is_letter()
} # sem_external_links_html

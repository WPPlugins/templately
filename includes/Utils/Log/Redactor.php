<?php

namespace Templately\Utils\Log;

/**
 * Masks secret values before anything reaches a Templately log.
 *
 * Rule: a key, password or token never reaches a log. The NAME of a field
 * stays (it is what makes a log line useful); its value becomes MASK.
 *
 * Two entry points, both pure (no WordPress calls, no state):
 *  - redact( $value ) walks an array or a stdClass and masks the value of
 *    every sensitive key, then scans each string it holds with redact_text().
 *    Use it on a structure BEFORE it is formatted (print_r, JSON).
 *  - redact_text( $text ) scans text that is already formatted: GraphQL
 *    inline arguments (`api_key:"..."`, `password:\"...\"` inside JSON), JSON,
 *    var_export and print_r output, query strings, and HTTP auth headers
 *    (`Authorization: Bearer ...`, as in the dev cURL mirror).
 *
 * Called at the sinks (`Helper::log()`, `LogFile::write()`, the dev
 * http-inspector store), so every caller is covered without changing it.
 *
 * A quoted value with no closing quote (a body cut at 500 bytes) is masked to
 * the end of its line. Known limit of the text scan: a print_r value that runs
 * over several lines is masked on its first line only; hand the structure to
 * redact() instead, which masks the whole value.
 *
 * Written for the PHP 7.2 floor.
 */
class Redactor {

	/** What a secret value is replaced with. */
	const MASK = '[redacted]';

	/** How deep redact() walks before it masks the rest (guards against cycles). */
	const MAX_DEPTH = 32;

	/**
	 * A key name that holds a secret somewhere in it. The word "token" is
	 * checked on its own in is_sensitive_key(), so `max_tokens` stays readable.
	 */
	const KEY_FRAGMENT = '(?:api[_-]?key|password|passwd|secret|token|authorization|credentials?|private[_-]?key|cookie)';

	/**
	 * Mask the sensitive values in any value a caller logs.
	 *
	 * Arrays stay arrays and stdClass objects stay stdClass; any other object
	 * becomes print_r()-style text of its fields (public, protected and private),
	 * masked field by field first. Scalars other than strings pass through unchanged.
	 *
	 * @param mixed $value The value to log.
	 * @return mixed The value with secrets masked.
	 */
	public static function redact( $value ) {
		return self::redact_value( $value, 0 );
	}

	/**
	 * Mask the secret values in formatted text.
	 *
	 * @param string $text Text that may carry secrets.
	 * @return string The text with every secret value masked.
	 */
	public static function redact_text( $text ) {
		if ( ! is_string( $text ) ) {
			return $text;
		}
		if ( '' === $text || ! preg_match( '/' . self::KEY_FRAGMENT . '|bearer|curl /i', $text ) ) {
			return $text;
		}

		$patterns = [
			// print_r lines: `[api_key] => value` (also `[token:protected] => value`).
			'/^(?<lead>[ \t]*\[(?<key>[A-Za-z0-9_\-]+)(?::[a-z]+)?\][ \t]*=>[ \t]*)(?<value>[^\r\n]*)$/m',
			// key, separator, value: GraphQL, JSON (escaped or not), var_export, query strings, headers.
			// A quoted value runs to its closing quote, or to the end of the line when it was cut off.
			// The key is bounded so a long unbroken run of letters cannot make the scan slow.
			'/(?<![A-Za-z0-9_\-])(?<lead>(?<key>[A-Za-z0-9_\-]{0,64}' . self::KEY_FRAGMENT . '[A-Za-z0-9_\-]{0,64})(?<close>\\\\*["\']?)[ \t]*(?:=>|:|=)[ \t]*)'
				. '(?<value>(?<esc>\\\\+)["\'].*?(?:(?<!\\\\)\k<esc>["\']|(?=[\r\n])|$)'
				. '|"(?:[^"\\\\]|\\\\.)*(?:"|\\\\?$)'
				. '|\'(?:[^\'\\\\]|\\\\.)*(?:\'|\\\\?$)'
				. '|(?:(?:Bearer|Basic|Token)[ \t]+)?[^\s,;&{}\[\]()"\'\\\\]+)/i',
		];

		// A Cookie header carries several cookies: mask all of them, to the end of
		// the header (a closing quote or the end of the line).
		$result = preg_replace( '/(?<![A-Za-z0-9_\-])((?:Set-)?Cookie[ \t]*:[ \t]*)(?!\[redacted\])[^\r\n\'"\\\\]+/i', '${1}' . self::MASK, $text );
		if ( null === $result ) {
			return self::MASK . ' (log entry withheld: it could not be scanned for secrets)';
		}
		$text = $result;

		foreach ( $patterns as $pattern ) {
			$result = preg_replace_callback( $pattern, [ __CLASS__, 'mask_match' ], $text );
			if ( null === $result ) {
				// The regex engine gave up (backtrack limit): never let the raw text through.
				return self::MASK . ' (log entry withheld: it could not be scanned for secrets)';
			}
			$text = $result;
		}

		// A bare bearer token with no key in front of it: `Bearer abc`. ("Basic" is
		// masked only after an Authorization key: on its own it is an ordinary word.)
		$result = preg_replace( '/\bBearer[ \t]+(?!\[redacted\])[A-Za-z0-9._~+\/=\-]{6,}/i', 'Bearer ' . self::MASK, $text );
		$text   = null === $result ? self::MASK : $result;

		// cURL cookie arguments, in a cURL line only: `-b 'name=value; ...'`, `--cookie "..."`.
		if ( false === stripos( $text, 'curl ' ) ) {
			return $text;
		}
		$result = preg_replace( '/(?<![A-Za-z0-9_\-])(-b|--cookie)([ \t]+)(\'[^\']*\'|"[^"]*"|\S+)/', '$1$2\'' . self::MASK . '\'', $text );

		return null === $result ? self::MASK : $result;
	}

	/**
	 * Whether a key names a secret: `api_key`, `apiKey`, `X-Templately-Apikey`,
	 * `password`, `client_secret`, `access_token`, `Authorization`, `Cookie`...
	 * Not `max_tokens` or `tokenizer`: "token" counts only as a whole word.
	 *
	 * @param mixed $key Array key or field name.
	 * @return bool
	 */
	public static function is_sensitive_key( $key ) {
		if ( ! is_string( $key ) || '' === $key ) {
			return false;
		}

		// Split camelCase into words: accessToken -> access_token.
		$normalized = strtolower( (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $key ) );

		// A field that says whether or how much (has_api_key, token_count) holds no secret.
		if ( preg_match( '/^(?:has|is)[_\-]|[_\-](?:status|count|label)$/', $normalized ) ) {
			return false;
		}

		if ( preg_match( '/api[_\-]?key|password|passwd|secret|authorization|credential|private[_\-]?key|cookie/', $normalized ) ) {
			return true;
		}

		return 1 === preg_match( '/(?<![a-z])token(?![a-z])/', $normalized );
	}

	/**
	 * preg_replace_callback() callback: keep the key, mask the value.
	 *
	 * @param array $match Named groups lead, key, value.
	 * @return string
	 */
	private static function mask_match( $match ) {
		if ( ! self::is_sensitive_key( $match['key'] ) ) {
			return $match[0];
		}

		$value = $match['value'];

		// print_r: a nested structure is masked key by key, not as a whole.
		if ( 'Array' === trim( $value ) || preg_match( '/ Object$/', trim( $value ) ) ) {
			return $match[0];
		}

		if ( '' === $value || self::MASK === $value || preg_match( '/^(?:true|false|null)$/i', $value ) ) {
			return $match[0];
		}

		// Keep the quoting so the line stays valid JSON or GraphQL. A value cut
		// off before its closing quote keeps only the opening one.
		if ( preg_match( '/^(\\\\*["\'])/', $value, $open ) ) {
			$quote  = $open[1];
			$closed = strlen( $value ) >= 2 * strlen( $quote ) && substr( $value, -strlen( $quote ) ) === $quote;

			return $match['lead'] . $quote . self::MASK . ( $closed ? $quote : '' );
		}

		return $match['lead'] . self::MASK;
	}

	/**
	 * @param mixed $value Value to redact.
	 * @param int   $depth Current depth.
	 * @return mixed
	 */
	private static function redact_value( $value, $depth ) {
		if ( is_string( $value ) ) {
			return self::redact_text( $value );
		}

		if ( is_array( $value ) ) {
			if ( $depth >= self::MAX_DEPTH ) {
				return self::MASK;
			}
			$out = [];
			foreach ( $value as $key => $item ) {
				$out[ $key ] = self::is_sensitive_key( $key ) && ! self::is_harmless_value( $item )
					? self::MASK
					: self::redact_value( $item, $depth + 1 );
			}
			return $out;
		}

		if ( $value instanceof \stdClass ) {
			if ( $depth >= self::MAX_DEPTH ) {
				return self::MASK;
			}
			$out = new \stdClass();
			foreach ( get_object_vars( $value ) as $key => $item ) {
				$out->$key = self::is_sensitive_key( $key ) && ! self::is_harmless_value( $item )
					? self::MASK
					: self::redact_value( $item, $depth + 1 );
			}
			return $out;
		}

		if ( is_object( $value ) ) {
			if ( $depth >= self::MAX_DEPTH ) {
				return self::MASK;
			}
			// Walk the object's fields (an array cast includes protected and private
			// ones) so a multi-line value or a nested credentials array is masked
			// whole, then format it as print_r would.
			$fields = [];
			foreach ( (array) $value as $key => $item ) {
				$name            = is_string( $key ) ? preg_replace( '/^\0[^\0]*\0/', '', $key ) : $key;
				$fields[ $name ] = self::is_sensitive_key( $name ) && ! self::is_harmless_value( $item )
					? self::MASK
					: self::redact_value( $item, $depth + 1 );
			}
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- formatting a log entry, as Helper::log() does.
			$text = print_r( $fields, true );

			return self::redact_text( get_class( $value ) . ' Object' . substr( $text, strlen( 'Array' ) ) );
		}

		return $value;
	}

	/**
	 * An empty value or a boolean says only whether a key is set, which helps
	 * debugging and leaks nothing.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_harmless_value( $value ) {
		return null === $value || '' === $value || is_bool( $value );
	}
}

<?php
/**
 * Crawler definition normalization and matching.
 *
 * @package CrawlerRecord
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'DZCR_Agent_Registry', false ) ) {
	/**
	 * Validates crawler definitions and provides the tracking lookup API.
	 *
	 * Bundled definitions are the trusted baseline. WordPress filters may customize
	 * them, but malformed groups, metadata, ordering, and regular expressions are
	 * normalized before either the request matcher or admin reports consume them.
	 *
	 * @since 1.0.0
	 */
	final class DZCR_Agent_Registry {
		/**
		 * Stores the bundled group tree used as the extension failure fallback.
		 *
		 * @since 1.0.0
		 * @var array Bundled crawler groups.
		 */
		private $defaults;

		/**
		 * Caches validated, ordered groups for the current request.
		 *
		 * @since 1.0.0
		 * @var array|null Validated crawler groups.
		 */
		private $groups;

		/**
		 * Stores built-in metadata restored after partial filtered replacements.
		 *
		 * @since 1.0.0
		 * @var array Bundled crawler metadata.
		 */
		private $default_metadata = array();

		/**
		 * Initializes the registry with bundled definitions used as a safe filter fallback.
		 *
		 * @since 1.0.0
		 *
		 * @param array $defaults Bundled crawler groups.
		 */
		public function __construct( array $defaults ) {
			$this->defaults = $defaults;
			foreach ( $defaults as $group ) {
				if ( ! empty( $group['items'] ) && is_array( $group['items'] ) ) {
					foreach ( $group['items'] as $key => $definition ) {
						$this->default_metadata[ $key ] = is_array( $definition ) ? $definition : array();
					}
				}
			}
		}

		/**
		 * Returns validated crawler groups after safely applying extension filters.
		 *
		 * @since 1.0.0
		 *
		 * @return array Validated crawler groups.
		 */
		public function groups() {
			if ( null !== $this->groups ) {
				return $this->groups;
			}
			try {
				/**
				 * Filters the bundled crawler groups before validation and matching.
				 *
				 * Invalid groups, definitions, or regular expressions are discarded, and
				 * exceptions restore the bundled definitions so tracking remains available.
				 *
				 * @since 1.0.0
				 *
				 * @param array $groups Bundled crawler groups keyed by provider name.
				 */
				$groups = apply_filters( 'dzcr_agent_groups', $this->defaults );
			} catch ( Throwable $exception ) {
				$groups = $this->defaults;
			}
			if ( ! is_array( $groups ) ) {
				$groups = $this->defaults;
			}
			$used = array();
			$registered_patterns = array();
			$companion_examples = array();
			foreach ( $groups as $group ) {
				foreach ( is_array( $group ) && isset( $group['items'] ) && is_array( $group['items'] ) ? $group['items'] : array() as $key => $definition ) {
					if ( is_string( $key ) ) {
						$used[ sanitize_key( $key ) ] = true;
					}
					if ( is_array( $definition ) && isset( $definition['pattern'] ) && is_string( $definition['pattern'] ) && ( $definition['type'] ?? '' ) !== 'robots-only' ) {
						$registered_patterns[] = $definition['pattern'];
					}
				}
			}
			foreach ( function_exists( 'dzcr_companion_definitions' ) ? dzcr_companion_definitions() : array() as $companion_id => $companion ) {
				$label = $companion['label'];
				if ( isset( $groups[ $label ] ) && ( ! is_array( $groups[ $label ] ) || ! isset( $groups[ $label ]['items'] ) || ! is_array( $groups[ $label ]['items'] ) ) ) {
					continue;
				}
				foreach ( $companion['agents'] as $key => $agent ) {
					if ( isset( $used[ $key ] ) ) {
						continue;
					}
					$overlap = false;
					foreach ( $agent['examples'] as $example ) {
						foreach ( $registered_patterns as $pattern ) {
							if ( ( '#' === substr( $pattern, 0, 1 ) && 1 === @preg_match( $pattern, $example ) ) || ( '#' !== substr( $pattern, 0, 1 ) && 0 === strcasecmp( $pattern, $example ) ) ) {
								$overlap = true;
							}
						}
					}
					foreach ( $companion_examples as $example ) {
						if ( 1 === @preg_match( $agent['pattern'], $example ) ) {
							$overlap = true;
						}
					}
					if ( $overlap ) {
						continue;
					}
					if ( ! isset( $groups[ $label ] ) ) {
						$groups[ $label ] = array( 'doc' => '', 'items' => array() );
					}
					$agent['_dzcr_companion_markers'] = $companion['markers'];
					$agent['_dzcr_companion_id'] = $companion_id;
					$groups[ $label ]['items'][ $key ] = $agent;
					$used[ $key ] = true;
					$registered_patterns[] = $agent['pattern'];
					$companion_examples = array_merge( $companion_examples, $agent['examples'] );
				}
			}
			try {
				/**
				 * Filters the display and matching order of crawler provider groups.
				 *
				 * Unlisted valid groups are appended after the requested order.
				 *
				 * @since 1.0.0
				 *
				 * @param string[] $order Provider keys in the preferred order.
				 */
				$order = apply_filters( 'dzcr_agents_order', array_keys( $groups ) );
			} catch ( Throwable $exception ) {
				$order = array_keys( $groups );
			}
			$order = is_array( $order ) ? $order : array_keys( $groups );
			$ordered = array();
			foreach ( array_merge( $order, array_keys( $groups ) ) as $group_key ) {
				if ( ( is_string( $group_key ) || is_int( $group_key ) ) && isset( $groups[ $group_key ] ) && ! isset( $ordered[ $group_key ] ) ) {
					$ordered[ $group_key ] = $groups[ $group_key ];
				}
			}

			foreach ( $ordered as $group_key => &$group ) {
				if ( ! is_array( $group ) || empty( $group['items'] ) || ! is_array( $group['items'] ) ) {
					unset( $ordered[ $group_key ] );
					continue;
				}
				$group['doc'] = isset( $group['doc'] ) && is_string( $group['doc'] ) ? $group['doc'] : '';
				foreach ( $group['items'] as $key => &$definition ) {
					if ( ! is_string( $key ) || ! is_array( $definition ) || empty( $definition['pattern'] ) || ! is_string( $definition['pattern'] ) || ! $this->valid_pattern( $definition['pattern'] ) ) {
						unset( $group['items'][ $key ] );
						continue;
					}
					$metadata = isset( $this->default_metadata[ $key ] ) ? $this->default_metadata[ $key ] : array();
					$definition += $metadata;
					$definition['label']         = ! empty( $definition['label'] ) && is_string( $definition['label'] ) ? $definition['label'] : $key;
					$definition['categories']    = $this->string_list( isset( $definition['categories'] ) ? $definition['categories'] : array() );
					$definition['robots_tokens'] = $this->string_list( isset( $definition['robots_tokens'] ) ? $definition['robots_tokens'] : array() );
					$definition['type']           = isset( $definition['type'] ) && in_array( $definition['type'], array( 'crawler', 'user-triggered', 'robots-only' ), true ) ? $definition['type'] : 'crawler';
					$definition['fallback']       = $this->string_list( isset( $definition['fallback'] ) ? $definition['fallback'] : array() );
					$definition['doc']            = isset( $definition['doc'] ) && is_string( $definition['doc'] ) ? $definition['doc'] : $group['doc'];
					$definition['description']    = isset( $definition['description'] ) && is_string( $definition['description'] ) ? $definition['description'] : '';
				}
				unset( $definition );
				if ( empty( $group['items'] ) ) {
					unset( $ordered[ $group_key ] );
				}
			}
			unset( $group );
			$this->groups = $ordered;
			return $this->groups;
		}

		/**
		 * Flattens the group tree for request matching and key-based report lookups.
		 *
		 * @since 1.0.0
		 *
		 * @return array<string,array<string,mixed>> Definitions keyed by crawler ID.
		 */
		public function flat() {
			$flat = array();
			foreach ( $this->groups() as $group ) {
				foreach ( $group['items'] as $key => $definition ) {
					$flat[ $key ] = $definition;
				}
			}
			return $flat;
		}

		/**
		 * Returns crawler keys matching the supplied UA.
		 *
		 * Existing definitions retain their established overlapping-match behavior.
		 * Additional matches are accepted only when no existing definition matches and
		 * exactly one additional definition matches, preventing ambiguous double counts.
		 *
		 * @since 1.0.0
		 *
		 * @param string $ua Bounded user-agent string.
		 * @return string[] Matching crawler keys.
		 */
		public function matching_keys( $ua ) {
			$keys = array();
			$companion_keys = array();
			foreach ( $this->flat() as $key => $definition ) {
				// Robots.txt control tokens support policy reporting but never match HTTP traffic.
				if ( isset( $definition['type'] ) && 'robots-only' === $definition['type'] ) {
					continue;
				}
				$markers = isset( $definition['_dzcr_companion_markers'] ) && is_array( $definition['_dzcr_companion_markers'] ) ? $definition['_dzcr_companion_markers'] : array();
				if ( $markers && ! array_filter( $markers, static function ( $marker ) use ( $ua ) { return is_string( $marker ) && false !== stripos( $ua, $marker ); } ) ) {
					continue;
				}
				$pattern = $definition['pattern'];
				if ( '#' === substr( $pattern, 0, 1 ) ) {
					$matched = @preg_match( $pattern, $ua );
					if ( 1 === $matched ) {
						if ( $markers ) { $companion_keys[] = $key; } else { $keys[] = $key; }
					}
				} elseif ( 0 === strcasecmp( $ua, $pattern ) ) {
					$keys[] = $key;
				}
			}
			return ! $keys && 1 === count( $companion_keys ) ? $companion_keys : $keys;
		}

		/**
		 * Converts filtered token or fallback metadata into a clean string list.
		 *
		 * @since 1.0.0
		 *
		 * @param mixed $value Filtered scalar or list value.
		 * @return string[] String values in their supplied order.
		 */
		private function string_list( $value ) {
			$value = is_array( $value ) ? $value : array( $value );
			return array_values( array_filter( $value, 'is_string' ) );
		}

		/**
		 * Checks that a regular-expression definition compiles before it reaches traffic.
		 *
		 * Plain-string definitions are always valid and are matched exactly.
		 *
		 * @since 1.0.0
		 *
		 * @param string $pattern Candidate regex or exact user-agent string.
		 * @return bool Whether the matcher can safely use the definition.
		 */
		private function valid_pattern( $pattern ) {
			return '#' !== substr( $pattern, 0, 1 ) || false !== @preg_match( $pattern, '' );
		}
	}
}

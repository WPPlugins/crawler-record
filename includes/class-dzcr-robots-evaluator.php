<?php
/**
 * Byte-safe robots.txt parsing and matching.
 *
 * @package CrawlerRecord
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'DZCR_Robots_Evaluator', false ) ) {
	/**
	 * Parses local robots.txt content for crawler access and usage-policy evaluation.
	 *
	 * The evaluator is deliberately free of filesystem and HTTP access. The controller
	 * supplies the active robots.txt bytes and relevant tokens, keeping retrieval,
	 * crawler or usage-policy evaluation, and presentation as separate responsibilities.
	 *
	 * @since 1.0.0
	 */
	final class DZCR_Robots_Evaluator {
		/**
		 * Summarizes rules bound to one exact usage-policy token.
		 *
		 * Wildcard crawler groups are intentionally excluded because usage-policy
		 * tokens are independent of crawler traffic rules. Duplicate exact groups
		 * are combined in source order, matching RFC 9309 group selection.
		 *
		 * @since 1.2.0
		 *
		 * @param string $contents Raw robots.txt bytes.
		 * @param string $token    Exact usage-policy token.
		 * @return array{present:bool,agents:string[],allow:string[],disallow:string[]} Policy rules.
		 */
		public function policy_summary( $contents, $token ) {
			$groups  = $this->matching_policy_groups( $this->parse( (string) $contents ), $token );
			$summary = array(
				'present'  => ! empty( $groups ),
				'agents'   => array(),
				'allow'    => array(),
				'disallow' => array(),
			);

			foreach ( $groups as $group ) {
				$summary['agents'] = array_merge( $summary['agents'], $group['agents'] );
				foreach ( $group['rules'] as $rule ) {
					$summary[ $rule['type'] ][] = $rule['path'];
				}
			}
			$summary['agents']   = array_values( array_unique( $summary['agents'] ) );
			$summary['allow']    = array_values( array_unique( $summary['allow'] ) );
			$summary['disallow'] = array_values( array_unique( $summary['disallow'] ) );
			return $summary;
		}

		/**
		 * Evaluates one path against an exact usage-policy token.
		 *
		 * A missing token means no preference was expressed. When the token exists,
		 * ordinary robots longest-match semantics determine the preference and an
		 * unmatched path is allowed by default. Wildcard groups never participate.
		 *
		 * @since 1.2.0
		 *
		 * @param string $contents Raw robots.txt bytes.
		 * @param string $token    Exact usage-policy token.
		 * @param string $path     Request path being evaluated.
		 * @return array{present:bool,allowed:bool,agents:string[],rule:string} Preference details.
		 */
		public function evaluate_policy( $contents, $token, $path ) {
			$groups = $this->matching_policy_groups( $this->parse( (string) $contents ), $token );
			$winner = $this->winning_rule( $groups, $path );
			$agents = array();
			foreach ( $groups as $group ) {
				$agents = array_merge( $agents, $group['agents'] );
			}

			return array(
				'present' => ! empty( $groups ),
				'allowed' => null === $winner || 'disallow' !== $winner['type'],
				'agents'  => array_values( array_unique( $agents ) ),
				'rule'    => null === $winner ? '' : ucfirst( $winner['type'] ) . ': ' . $winner['rule'],
			);
		}

		/**
		 * Evaluates robots groups and returns the longest applicable path rule.
		 *
		 * Exact crawler groups take precedence over wildcard groups. Fallback tokens are
		 * used only when the crawler has no exact group, matching documented inheritance
		 * such as Applebot's Googlebot fallback behavior.
		 *
		 * @since 1.0.0
		 *
		 * @param string   $contents        Raw robots.txt bytes.
		 * @param string[] $tokens          Primary robots user-agent tokens.
		 * @param string   $path            Request path being evaluated.
		 * @param string[] $fallback_tokens Optional. Fallback tokens. Default empty array.
		 * @return array{allowed:bool,agents:string[],rule:string} Winning policy details.
		 */
		public function evaluate( $contents, array $tokens, $path, array $fallback_tokens = array() ) {
			$groups = $this->parse( (string) $contents );
			$matched = $this->matching_groups( $groups, $tokens );
			if ( empty( $matched ) && ! empty( $fallback_tokens ) ) {
				$matched = $this->matching_groups( $groups, $fallback_tokens );
			}
			if ( empty( $matched ) ) {
				$matched = $this->matching_groups( $groups, array( '*' ), true );
			}

			$winner = $this->winning_rule( $matched, $path );

			$agents = array();
			foreach ( $matched as $group ) {
				$agents = array_merge( $agents, $group['agents'] );
			}
			return array(
				'allowed' => null === $winner || 'disallow' !== $winner['type'],
				'agents'  => array_values( array_unique( $agents ) ),
				'rule'    => null === $winner ? '' : ucfirst( $winner['type'] ) . ': ' . $winner['rule'],
			);
		}

		/**
		 * Selects the most specific matching rule from already selected groups.
		 *
		 * @since 1.2.0
		 *
		 * @param array<int,array<string,mixed>> $groups Selected exact or wildcard groups.
		 * @param string                         $path   Request path being evaluated.
		 * @return array{type:string,rule:string,length:int}|null Winning rule.
		 */
		private function winning_rule( array $groups, $path ) {
			$winner = null;
			foreach ( $groups as $group ) {
				foreach ( $group['rules'] as $rule ) {
					$match_length = $this->rule_match_length( $path, $rule['path'] );
					if ( false === $match_length ) {
						continue;
					}
					if ( null === $winner || $match_length > $winner['length'] || ( $match_length === $winner['length'] && 'allow' === $rule['type'] && 'allow' !== $winner['type'] ) ) {
						$winner = array(
							'type'   => $rule['type'],
							'rule'   => $rule['path'],
							'length' => $match_length,
						);
					}
				}
			}
			return $winner;
		}

		/**
		 * Parses robots.txt bytes into ordered user-agent groups and access rules.
		 *
		 * @since 1.0.0
		 *
		 * @param string $contents Raw robots.txt bytes; malformed UTF-8 is tolerated.
		 * @return array<int,array{agents:string[],exact_agents:string[],rules:array<int,array{type:string,path:string}>}> Parsed groups.
		 */
		public function parse( $contents ) {
			$lines = preg_split( '/\r\n|\r|\n/', (string) $contents );
			if ( ! is_array( $lines ) ) {
				$lines = array( (string) $contents );
			}
			$groups = array();
			$agents = array();
			$exact_agents = array();
			$rules  = array();
			$has_rules = false;

			/**
			 * Finalizes the current robots group before parsing the next one.
			 *
			 * The closure captures parser state by reference so a completed group is
			 * appended and the working buffers are reset as one operation.
			 *
			 * @since 1.0.0
			 */
			$flush = static function () use ( &$groups, &$agents, &$exact_agents, &$rules, &$has_rules ) {
				if ( ! empty( $agents ) ) {
					$groups[] = array( 'agents' => $agents, 'exact_agents' => $exact_agents, 'rules' => $rules );
				}
				$agents = array();
				$exact_agents = array();
				$rules = array();
				$has_rules = false;
			};

			foreach ( $lines as $raw ) {
				$line = preg_replace( '/#.*/', '', (string) $raw );
				$line = is_string( $line ) ? trim( $line ) : '';
				if ( '' === $line || false === strpos( $line, ':' ) ) {
					continue;
				}
				list( $field, $value ) = array_map( 'trim', explode( ':', $line, 2 ) );
				$field = strtolower( $field );
				if ( 'user-agent' === $field ) {
					if ( ! empty( $agents ) && $has_rules ) {
						$flush();
					}
					if ( '' !== $value ) {
						$agents[] = $this->normalize_token( $value );
						$exact_agents[] = strtolower( trim( (string) $value ) );
					}
				} elseif ( 'allow' === $field || 'disallow' === $field ) {
					$has_rules = true;
					if ( '' !== $value ) {
						$rules[] = array( 'type' => $field, 'path' => $value );
					}
				}
			}
			$flush();
			return $groups;
		}

		/**
		 * Selects exact agent groups, or wildcard groups when explicitly requested.
		 *
		 * @since 1.0.0
		 *
		 * @param array<int,array<string,mixed>> $groups        Parsed robots groups.
		 * @param string[]                       $tokens        Normalized candidates.
		 * @param bool                           $wildcard_only Optional. Match only wildcards. Default false.
		 * @return array<int,array<string,mixed>> Applicable groups in source order.
		 */
		private function matching_groups( array $groups, array $tokens, $wildcard_only = false ) {
			$tokens = array_map( array( $this, 'normalize_token' ), $tokens );
			$matches = array();
			foreach ( $groups as $group ) {
				foreach ( $group['agents'] as $agent ) {
					$is_match = $wildcard_only ? '*' === $agent : in_array( $agent, $tokens, true ) && '*' !== $agent;
					if ( $is_match ) {
						$matches[] = $group;
						break;
					}
				}
			}
			return $matches;
		}

		/**
		 * Selects groups naming one policy token exactly, apart from ASCII case.
		 *
		 * Policy tokens do not inherit the crawler registry's compatibility
		 * normalization, and wildcard groups are never considered.
		 *
		 * @since 1.2.0
		 *
		 * @param array<int,array<string,mixed>> $groups Parsed robots groups.
		 * @param string                         $token  Exact policy token.
		 * @return array<int,array<string,mixed>> Matching groups in source order.
		 */
		private function matching_policy_groups( array $groups, $token ) {
			$token   = strtolower( trim( (string) $token ) );
			$matches = array();
			foreach ( $groups as $group ) {
				$agents = isset( $group['exact_agents'] ) && is_array( $group['exact_agents'] ) ? $group['exact_agents'] : $group['agents'];
				foreach ( $agents as $agent ) {
					if ( '*' !== $agent && $token === strtolower( trim( (string) $agent ) ) ) {
						$matches[] = $group;
						break;
					}
				}
			}
			return $matches;
		}

		/**
		 * Normalizes a robots user-agent token for case-insensitive comparison.
		 *
		 * @since 1.0.0
		 *
		 * @param mixed $token Token parsed from robots.txt or supplied by the registry.
		 * @return string Lowercase token with common Unicode hyphens normalized.
		 */
		private function normalize_token( $token ) {
			$token = strtolower( trim( (string) $token ) );
			$normalized = preg_replace( '/[\x{2010}-\x{2015}\x{2212}\x{FE58}\x{FE63}\x{FF0D}]/u', '-', $token );
			return is_string( $normalized ) ? $normalized : $token;
		}

		/**
		 * Returns a rule's specificity when its wildcard expression matches a path.
		 *
		 * @since 1.0.0
		 *
		 * @param string $path Normalized request path candidate.
		 * @param string $rule Robots Allow or Disallow path expression.
		 * @return int|false Non-wildcard match length, or false when not applicable.
		 */
		private function rule_match_length( $path, $rule ) {
			$path = $this->normalize_path( $path );
			$rule = $this->normalize_path( $rule );
			$anchored = '$' === substr( $rule, -1 );
			if ( $anchored ) {
				$rule = substr( $rule, 0, -1 );
			}
			$quoted = preg_quote( $rule, '#' );
			$pattern = '#^' . str_replace( '\\*', '.*', $quoted ) . ( $anchored ? '\\z' : '' ) . '#';
			$result = @preg_match( $pattern, $path, $matches );
			if ( 1 !== $result ) {
				return false;
			}
			return strlen( str_replace( '*', '', $rule ) );
		}

		/**
		 * Normalizes a path without changing encoded reserved delimiters.
		 *
		 * @since 1.0.0
		 *
		 * @param mixed $path Request or rule path.
		 * @return string Absolute path with unreserved percent-escapes decoded.
		 */
		private function normalize_path( $path ) {
			$path = (string) $path;
			if ( '' === $path || '/' !== $path[0] ) {
				$path = '/' . ltrim( $path, '/' );
			}
			// Decode only unreserved characters so encoded reserved delimiters keep their meaning.
			return preg_replace_callback(
				'/%[0-9A-Fa-f]{2}/',
				/**
				 * Decodes only RFC unreserved bytes and normalizes other escapes to uppercase.
				 *
				 * @since 1.0.0
				 *
				 * @param string[] $match Regular-expression match containing one escape.
				 * @return string Decoded byte or normalized percent escape.
				 */
				static function ( $match ) {
					$character = chr( hexdec( substr( $match[0], 1 ) ) );
					return preg_match( '/[A-Za-z0-9._~-]/', $character ) ? $character : strtoupper( $match[0] );
				},
				$path
			);
		}
	}
}

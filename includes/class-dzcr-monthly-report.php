<?php
/**
 * Local, bounded report calculations and email-safe presentation.
 *
 * @package CrawlerRecord
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Shares the core's normalized dashboard observations without recording requests. */
class DZCR_Monthly_Report {
	/**
	 * Summarizes normalized dashboard inputs for the previous calendar month.
	 *
	 * The dashboard provider supplies configured provider and purpose order plus its
	 * already-bounded unique-URL estimate so the email can provide useful context without
	 * receiving or retaining URL-level or user-agent data. Purpose counts overlap
	 * when a crawler has more than one documented use.
	 *
	 * @since 1.1.0
	 * @since 1.2.0 Added overlapping purpose totals.
	 * @since 1.3.0 Changed activity totals to the previous calendar month.
	 *
	 * @param array $input Core-provided aggregates, crawler states, labels, and URL count.
	 * @return array Bounded metrics without URLs or user agents.
	 */
	public static function calculate( array $input ) {
		$timezone         = wp_timezone();
		$today            = new DateTimeImmutable( 'today', $timezone );
		$current_month    = $today->modify( 'first day of this month' );
		$report_month     = $current_month->modify( '-1 month' );
		$report_month_end = $current_month->modify( '-1 day' );
		$start            = $report_month->format( 'Y-m-d' );
		$end              = $report_month_end->format( 'Y-m-d' );
		$window           = array();
		$fixed_mix        = isset( $input['mix'] ) && is_array( $input['mix'] );
		$result           = array(
			'version'     => 4,
			'generated'   => time(),
			'month'       => $report_month->format( 'Y-m' ),
			'start'       => $start,
			'end'         => $end,
			'incomplete_coverage' => self::has_incomplete_coverage( $today ),
			'total'       => 0,
			'unique_urls' => isset( $input['unique_urls'] ) && is_numeric( $input['unique_urls'] ) ? max( 0, (int) $input['unique_urls'] ) : 0,
			'responses'   => array( '2xx' => 0, '3xx' => 0, '4xx' => 0, 'unknown' => 0 ),
			'mix'         => array(),
			'purposes'    => array(),
			'status'      => array( 'Active' => 0, 'Stale' => 0, 'Never seen' => 0 ),
			'stale'       => array( '29–60 days' => 0, '61–90 days' => 0, '91–180 days' => 0, '181–365 days' => 0, 'Over 365 days' => 0 ),
		);

		foreach ( isset( $input['purpose_labels'] ) && is_array( $input['purpose_labels'] ) ? array_slice( $input['purpose_labels'], 0, 20, true ) : array() as $purpose_id => $purpose_label ) {
			$purpose_id    = is_scalar( $purpose_id ) ? substr( (string) $purpose_id, 0, 100 ) : '';
			$purpose_label = is_scalar( $purpose_label ) ? substr( (string) $purpose_label, 0, 200 ) : '';
			if ( '' !== $purpose_id && '' !== $purpose_label && ! isset( $result['purposes'][ $purpose_id ] ) ) {
				$result['purposes'][ $purpose_id ] = array( 'label' => $purpose_label, 'visits' => 0 );
			}
		}

		foreach ( isset( $input['mix'] ) && is_array( $input['mix'] ) ? array_slice( $input['mix'], 0, 100 ) : array() as $group ) {
			if ( is_scalar( $group ) ) {
				$group = substr( (string) $group, 0, 200 );
				if ( '' !== $group && ! isset( $result['mix'][ $group ] ) ) {
					$result['mix'][ $group ] = 0;
				}
			}
		}

		for ( $date = $report_month; $date <= $report_month_end; $date = $date->modify( '+1 day' ) ) {
			$window[ $date->format( 'Y-m-d' ) ] = true;
		}
		foreach ( isset( $input['aggregates'] ) && is_array( $input['aggregates'] ) ? $input['aggregates'] : array() as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['day'] ) || ! is_string( $row['day'] ) || ! isset( $window[ $row['day'] ] ) ) {
				continue;
			}
			$count = isset( $row['total'] ) && is_numeric( $row['total'] ) ? max( 0, (int) $row['total'] ) : 0;
			$result['total'] += $count;
			$group = isset( $row['group'] ) && is_scalar( $row['group'] ) ? substr( (string) $row['group'], 0, 200 ) : '';
			if ( '' !== $group && ( ! $fixed_mix || isset( $result['mix'][ $group ] ) ) ) {
				$result['mix'][ $group ] = ( $result['mix'][ $group ] ?? 0 ) + $count;
			}
			$counted_purposes = array();
			foreach ( isset( $row['categories'] ) && is_array( $row['categories'] ) ? $row['categories'] : array() as $purpose_id ) {
				$purpose_id = is_scalar( $purpose_id ) ? substr( (string) $purpose_id, 0, 100 ) : '';
				if ( '' === $purpose_id || isset( $counted_purposes[ $purpose_id ] ) ) {
					continue;
				}
				$counted_purposes[ $purpose_id ] = true;
				if ( isset( $result['purposes'][ $purpose_id ] ) ) {
					$result['purposes'][ $purpose_id ]['visits'] += $count;
				}
			}
			foreach ( isset( $row['statuses'] ) && is_array( $row['statuses'] ) ? $row['statuses'] : array() as $code => $amount ) {
				if ( ! is_numeric( $amount ) ) {
					continue;
				}
				$code = (int) $code;
				if ( $code >= 500 && $code <= 599 ) {
					continue;
				}
				$family = $code >= 200 && $code < 500 ? (string) floor( $code / 100 ) . 'xx' : 'unknown';
				$result['responses'][ $family ] += max( 0, (int) $amount );
			}
		}

		foreach ( isset( $input['states'] ) && is_array( $input['states'] ) ? $input['states'] : array() as $state ) {
			if ( ! is_array( $state ) ) {
				continue;
			}
			$status = isset( $state['status'] ) && is_scalar( $state['status'] ) ? (string) $state['status'] : '';
			$bucket = isset( $state['bucket'] ) && is_scalar( $state['bucket'] ) ? (string) $state['bucket'] : '';
			$label  = array( 'green' => 'Active', 'yellow' => 'Stale', 'red' => 'Never seen' )[ $status ] ?? 'Never seen';
			++$result['status'][ $label ];
			$buckets = array( '29_60' => '29–60 days', '61_90' => '61–90 days', '91_180' => '91–180 days', '181_365' => '181–365 days', '365_plus' => 'Over 365 days' );
			if ( isset( $buckets[ $bucket ] ) ) {
				++$result['stale'][ $buckets[ $bucket ] ];
			}
		}

		return $result;
	}

	/**
	 * Detects when the previous month extends beyond the retained daily window.
	 * Missing daily buckets cannot establish coverage because days without visits
	 * have no bucket. Use the retention boundary instead.
	 *
	 * @param DateTimeImmutable $today Current date in the site's timezone.
	 * @return bool Whether some of the previous month falls outside the window.
	 */
	public static function has_incomplete_coverage( DateTimeImmutable $today ) {
		$month_start = $today->modify( 'first day of this month' )->modify( '-1 month' )->setTime( 0, 0 );
		$oldest      = $today->setTime( 0, 0 )->modify( '-31 days' );
		return $month_start < $oldest;
	}

	/**
	 * Returns the localized month-and-year label for the report period.
	 *
	 * @param array $report Monthly report summary.
	 * @return string Site-local month and year.
	 */
	public static function month_label( array $report ) {
		$timezone = wp_timezone();
		$month    = isset( $report['month'] ) && is_string( $report['month'] )
			? DateTimeImmutable::createFromFormat( '!Y-m', $report['month'], $timezone )
			: false;
		if ( false !== $month && $month->format( 'Y-m' ) === $report['month'] ) {
			return wp_date( 'F Y', $month->getTimestamp(), $timezone );
		}
		$generated = isset( $report['generated'] ) && is_numeric( $report['generated'] ) ? (int) $report['generated'] : time();
		return wp_date( 'F Y', $generated, $timezone );
	}

	/**
	 * Returns the approved subject before the transport strips header newlines.
	 *
	 * @param array $report Monthly report summary.
	 * @return string Month, report name, and site name.
	 */
	public static function subject( array $report ) {
		/* translators: 1: report month and year, 2: site name. */
		return sprintf( __( '%1$s Crawler Report — %2$s', 'crawler-record' ), self::month_label( $report ), (string) get_bloginfo( 'name' ) );
	}

	/**
	 * Formats a stored local calendar date using the site's WordPress date setting.
	 *
	 * @param mixed $date Candidate Y-m-d calendar date.
	 * @return string Site-formatted date, or empty when invalid.
	 */
	private static function date_label( $date ) {
		$parsed = is_string( $date ) ? DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() ) : false;
		$format = get_option( 'date_format' );
		$format = is_string( $format ) && '' !== $format ? $format : 'F j, Y';
		return false !== $parsed ? wp_date( $format, $parsed->getTimestamp(), wp_timezone() ) : '';
	}

	/**
	 * Accepts only absolute HTTP(S) links before contextual email escaping.
	 *
	 * @param mixed $url Candidate link.
	 * @return string Valid absolute link, or empty when invalid.
	 */
	private static function http_url( $url ) {
		$scheme = is_string( $url ) ? wp_parse_url( $url, PHP_URL_SCHEME ) : '';
		$host   = is_string( $url ) ? wp_parse_url( $url, PHP_URL_HOST ) : '';
		if ( ! is_string( $url ) || ! in_array( $scheme, array( 'http', 'https' ), true ) || ! is_string( $host ) || '' === $host ) {
			return '';
		}
		return $url;
	}

	/**
	 * Renders one full-width summary value using restrained dashboard colors.
	 *
	 * @param string $label      Metric label.
	 * @param mixed  $value      Nonnegative count.
	 * @param string $context    Metric scope.
	 * @param string $color      Trusted accent color.
	 * @param string $background Trusted background color.
	 * @return string Escaped email table row.
	 */
	private static function card( $label, $value, $context, $color, $background ) {
		return '<tr><td style="padding:0 0 10px"><div style="border:1px solid #dcdcde;border-left:6px solid ' . esc_attr( $color ) . ';background:' . esc_attr( $background ) . ';padding:14px 16px"><div style="font-size:13px;color:#50575e">' . esc_html( $label ) . '</div><div style="font-size:28px;line-height:1.2;font-weight:700;color:#1d2327">' . esc_html( number_format_i18n( max( 0, (int) $value ) ) ) . '</div><div style="font-size:12px;color:#646970">' . esc_html( $context ) . '</div></div></td></tr>';
	}

	/**
	 * Renders a compact label/count table that remains readable without styling.
	 *
	 * @param array  $rows          Label-to-count map.
	 * @param string $first_heading First column heading.
	 * @param string $count_heading Count column heading.
	 * @param bool   $include_share Whether to include percentage share.
	 * @return string Escaped email table.
	 */
	private static function count_table( array $rows, $first_heading, $count_heading, $include_share = false ) {
		$total = array_sum( array_map( 'intval', $rows ) );
		$html  = '<table role="table" style="width:100%;border-collapse:collapse;margin:0 0 24px"><thead><tr><th scope="col" style="text-align:left;padding:8px;border-bottom:2px solid #c3c4c7">' . esc_html( $first_heading ) . '</th><th scope="col" style="text-align:right;padding:8px;border-bottom:2px solid #c3c4c7">' . esc_html( $count_heading ) . '</th>';
		if ( $include_share ) {
			$html .= '<th scope="col" style="text-align:right;padding:8px;border-bottom:2px solid #c3c4c7">' . esc_html__( 'Share', 'crawler-record' ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ( $rows as $label => $count ) {
			$count = max( 0, (int) $count );
			$html .= '<tr><th scope="row" style="text-align:left;font-weight:400;padding:8px;border-bottom:1px solid #dcdcde">' . esc_html( $label ) . '</th><td style="text-align:right;padding:8px;border-bottom:1px solid #dcdcde">' . esc_html( number_format_i18n( $count ) ) . '</td>';
			if ( $include_share ) {
				$share = $total > 0 ? $count / $total * 100 : 0;
				$html .= '<td style="text-align:right;padding:8px;border-bottom:1px solid #dcdcde">' . esc_html( number_format_i18n( $share, 1 ) . '%' ) . '</td>';
			}
			$html .= '</tr>';
		}
		return $html . '</tbody></table>';
	}

	/**
	 * Renders the numbers-first monthly report with no external assets or scripts.
	 *
	 * @since 1.1.0
	 * @since 1.2.0 Added the optional purpose summary for version-three reports.
	 *
	 * @param array  $report      Monthly report summary.
	 * @param string $unsubscribe Recipient-specific public link, empty for previews.
	 * @return string Escaped HTML email body.
	 */
	public static function render( array $report, $unsubscribe = '' ) {
		$month         = self::month_label( $report );
		$start         = self::date_label( $report['start'] ?? '' );
		$end           = self::date_label( $report['end'] ?? '' );
		$generated     = isset( $report['generated'] ) && is_numeric( $report['generated'] ) ? (int) $report['generated'] : time();
		$generated_on  = self::date_label( wp_date( 'Y-m-d', $generated, wp_timezone() ) );
		$site_name     = (string) get_bloginfo( 'name' );
		$home_url      = self::http_url( home_url( '/' ) );
		$dashboard_url = self::http_url( admin_url( 'admin.php?page=' . DZCR_ADMIN_SLUG ) );
		$guide_url     = 'https://www.dizzysoft.com/crawler-record-plugin-for-wordpress/';
		$unsubscribe   = self::http_url( $unsubscribe );
		$site          = esc_html( $site_name );
		if ( '' !== $home_url ) {
			$site = '<a href="' . esc_url( $home_url ) . '" style="color:#50575e;text-decoration:none">' . $site . '</a>';
		}

		$html  = '<!doctype html><html lang="' . esc_attr( (string) get_bloginfo( 'language' ) ) . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div style="box-sizing:border-box;max-width:620px;margin:0 auto;padding:20px;font:16px/1.5 Arial,sans-serif;color:#1d2327">';
		/* translators: %s: report month and year. */
		$heading = sprintf( __( '%s Crawler Report', 'crawler-record' ), $month );
		/* translators: %s: report month and year. */
		$month_context = sprintf( __( 'During %s', 'crawler-record' ), $month );
		/* translators: %s: report month and year. */
		$mix_heading = sprintf( __( 'Crawler mix — %s', 'crawler-record' ), $month );
		/* translators: %s: report month and year. */
		$purpose_heading = sprintf( __( 'Crawler visits by purpose — %s', 'crawler-record' ), $month );
		$html .= '<p style="margin:0 0 8px;color:#50575e">' . $site . '</p><h1 style="margin:0 0 8px;font-size:28px;line-height:1.25">' . esc_html( $heading ) . '</h1>';
		/* translators: 1: report start date, 2: report end date. */
		$html .= '<p style="margin:0 0 24px;color:#50575e">' . esc_html( sprintf( __( 'Crawler activity recorded from %1$s through %2$s.', 'crawler-record' ), $start, $end ) ) . '</p>';
		if ( ! empty( $report['incomplete_coverage'] ) ) {
			$html .= '<p style="margin:0 0 24px;padding:12px;border-left:4px solid #dba617;background:#fcf9e8">' . esc_html__( 'This report ran late, so some days are outside the retained activity window. Monthly totals may be incomplete.', 'crawler-record' ) . '</p>';
		}

		$html .= '<table role="presentation" style="width:100%;border-collapse:collapse;margin:0 0 20px"><tbody>';
		$html .= self::card( __( 'Crawler visits', 'crawler-record' ), $report['total'] ?? 0, $month_context, '#2271b1', '#f0f6fc' );
		$html .= self::card( __( 'Unique URLs', 'crawler-record' ), $report['unique_urls'] ?? 0, __( 'In the latest recorded visits', 'crawler-record' ), '#2271b1', '#f0f6fc' );
		$html .= self::card( __( 'Success (2xx)', 'crawler-record' ), $report['responses']['2xx'] ?? 0, $month_context, '#00a32a', '#edfaef' );
		$html .= self::card( __( 'Redirects (3xx)', 'crawler-record' ), $report['responses']['3xx'] ?? 0, $month_context, '#dba617', '#fcf9e8' );
		$html .= self::card( __( 'Request errors (4xx)', 'crawler-record' ), $report['responses']['4xx'] ?? 0, $month_context, '#d63638', '#fcf0f1' );
		$html .= '</tbody></table>';

		$html .= '<h2 style="margin:28px 0 8px;font-size:21px">' . esc_html( $mix_heading ) . '</h2>';
		$html .= self::count_table( isset( $report['mix'] ) && is_array( $report['mix'] ) ? $report['mix'] : array(), __( 'Provider', 'crawler-record' ), __( 'Visits', 'crawler-record' ), true );

		if ( isset( $report['purposes'] ) && is_array( $report['purposes'] ) && ! empty( $report['purposes'] ) ) {
			$purpose_rows = array();
			foreach ( $report['purposes'] as $purpose ) {
				if ( ! is_array( $purpose ) || ! isset( $purpose['label'] ) || ! is_scalar( $purpose['label'] ) ) {
					continue;
				}
				$label = substr( (string) $purpose['label'], 0, 200 );
				if ( '' !== $label ) {
					$purpose_rows[ $label ] = isset( $purpose['visits'] ) && is_numeric( $purpose['visits'] ) ? max( 0, (int) $purpose['visits'] ) : 0;
				}
			}
			if ( ! empty( $purpose_rows ) ) {
				$html .= '<h2 style="margin:28px 0 8px;font-size:21px">' . esc_html( $purpose_heading ) . '</h2>';
				$html .= self::count_table( $purpose_rows, __( 'Purpose', 'crawler-record' ), __( 'Visits', 'crawler-record' ) );
				$html .= '<p style="margin:-14px 0 24px;color:#646970;font-size:13px">' . esc_html__( 'A crawler with multiple purposes is counted in each applicable row, so these values do not form a single total.', 'crawler-record' ) . '</p>';
			}
		}

		$html .= '<h2 style="margin:28px 0 4px;font-size:21px">' . esc_html__( 'Current crawler status', 'crawler-record' ) . '</h2>';
		/* translators: %s: site-formatted report generation date. */
		$html .= '<p style="margin:0 0 8px;color:#50575e">' . esc_html( sprintf( __( 'As of %s', 'crawler-record' ), $generated_on ) ) . '</p>';
		$status_labels = array( 'Active' => __( 'Active', 'crawler-record' ), 'Stale' => __( 'Stale', 'crawler-record' ), 'Never seen' => __( 'Never seen', 'crawler-record' ) );
		$status_rows   = array();
		foreach ( $status_labels as $key => $label ) {
			$status_rows[ $label ] = max( 0, (int) ( $report['status'][ $key ] ?? 0 ) );
		}
		$html .= self::count_table( $status_rows, __( 'Status', 'crawler-record' ), __( 'Crawlers', 'crawler-record' ) );

		$html .= '<h2 style="margin:28px 0 8px;font-size:21px">' . esc_html__( 'Crawlers not seen recently', 'crawler-record' ) . '</h2>';
		$stale_labels = array(
			'29–60 days'    => __( '29–60 days', 'crawler-record' ),
			'61–90 days'    => __( '61–90 days', 'crawler-record' ),
			'91–180 days'   => __( '91–180 days', 'crawler-record' ),
			'181–365 days'  => __( '181–365 days', 'crawler-record' ),
			'Over 365 days' => __( 'Over 365 days', 'crawler-record' ),
		);
		$stale_rows = array();
		foreach ( $stale_labels as $key => $label ) {
			$stale_rows[ $label ] = max( 0, (int) ( $report['stale'][ $key ] ?? 0 ) );
		}
		$html .= self::count_table( $stale_rows, __( 'Time since latest visit', 'crawler-record' ), __( 'Crawlers', 'crawler-record' ) );

		if ( '' !== $dashboard_url ) {
			$html .= '<p style="margin:30px 0 16px"><a href="' . esc_url( $dashboard_url ) . '" style="display:inline-block;background:#2271b1;color:#fff;text-decoration:none;font-weight:600;padding:11px 18px;border-radius:4px">' . esc_html__( 'View crawler dashboard', 'crawler-record' ) . '</a></p>';
		}
		$html .= '<p style="margin:0 0 24px"><a href="' . esc_url( $guide_url ) . '" style="color:#135e96">' . esc_html__( 'How to use this plugin', 'crawler-record' ) . '</a></p>';
		$html .= '<p style="margin:24px 0 8px;font-size:13px;color:#646970">' . esc_html__( 'Counts reflect crawler requests observed by WordPress. Responses handled before WordPress runs are not included.', 'crawler-record' ) . '</p>';
		if ( '' !== $unsubscribe ) {
			$html .= '<p style="margin:8px 0;font-size:13px"><a href="' . esc_url( $unsubscribe ) . '" style="color:#50575e">' . esc_html__( 'Unsubscribe', 'crawler-record' ) . '</a></p>';
		}
		return $html . '</div></body></html>';
	}
}

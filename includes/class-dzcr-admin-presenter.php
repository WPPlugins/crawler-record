<?php
/**
 * Shared, escaped admin presentation helpers.
 *
 * @package CrawlerRecord
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'DZCR_Admin_Presenter', false ) ) {
	/**
	 * Formats trusted state values as escaped fragments for WordPress admin screens.
	 *
	 * Keeping shared formatting here ensures the dashboard, editor meta box, detail
	 * report, and admin bar interpret timestamps and statuses consistently.
	 *
	 * @since 1.0.0
	 */
	final class DZCR_Admin_Presenter {
		/**
		 * Formats one stored timestamp as relative and site-local absolute time.
		 *
		 * @since 1.0.0
		 *
		 * @param float|string $timestamp Stored Unix timestamp, including optional microseconds.
		 * @return string Escaped HTML suitable for an admin table cell.
		 */
		public function last_seen( $timestamp ) {
			if ( ! $timestamp ) {
				return '<em>' . esc_html__( 'Not Yet', 'crawler-record' ) . '</em>';
			}
			$seconds = (int) floor( (float) $timestamp );
			$human   = human_time_diff( $seconds, time() ) . ' ' . __( 'ago', 'crawler-record' );
			$local   = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $seconds );
			return '<strong>' . esc_html( $human ) . '</strong><br><span style="color:#666;">' . esc_html( $local ) . '</span>';
		}

		/**
		 * Builds a compact, escaped crawler status line for the front-end admin bar.
		 *
		 * @since 1.0.0
		 *
		 * @param string       $label     Human-readable crawler label.
		 * @param float|string $timestamp Stored Unix timestamp.
		 * @param string       $suffix    Optional. Context appended to the label. Default empty.
		 * @return string Escaped label and visit time.
		 */
		public function admin_bar_line( $label, $timestamp, $suffix = '' ) {
			$label_html = esc_html( $label ) . ( $suffix ? ' ' . esc_html( $suffix ) : '' );
			if ( ! $timestamp ) {
				return $label_html . ' - ' . esc_html__( 'Not Yet', 'crawler-record' );
			}
			$seconds = (int) floor( (float) $timestamp );
			$human   = human_time_diff( $seconds, time() ) . ' ' . __( 'ago', 'crawler-record' );
			$local   = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $seconds );
			return $label_html . ' - ' . esc_html( $human ) . ' (' . esc_html( $local ) . ')';
		}

		/**
		 * Formats a validated HTTP response code as a semantic color badge.
		 *
		 * @since 1.0.0
		 *
		 * @param int $status HTTP status, or zero when no response was retained.
		 * @return string Escaped badge HTML shared by all reports.
		 */
		public function http_status_badge( $status ) {
			$status = (int) $status;
			if ( $status < 100 || $status > 599 ) {
				return '<span style="display:inline-block;padding:2px 6px;border-radius:4px;background:#f1f1f1;color:#555;">' . esc_html__( 'Not recorded', 'crawler-record' ) . '</span>';
			}
			$background = '#e6ffed';
			$color      = '#04642d';
			if ( $status >= 300 && $status < 400 ) {
				$background = '#fff8e5';
				$color      = '#7a4b00';
			} elseif ( $status >= 400 ) {
				$background = '#ffecec';
				$color      = '#8a1f11';
			}
			return '<span style="display:inline-block;min-width:38px;padding:2px 6px;border-radius:4px;text-align:center;background:' . esc_attr( $background ) . ';color:' . esc_attr( $color ) . ';">' . esc_html( (string) $status ) . '</span>';
		}
	}
}

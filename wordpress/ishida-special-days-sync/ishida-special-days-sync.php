<?php
/**
 * Plugin Name: 特別診療日の自動記入
 * Description: 毎日1回、予約システム（monshin.ishidahihuka.jp）から今月から3か月分の祝日などをもらい、「設定 → 特別診療日」に新しく入る月だけを書きます。すでに載っている月（手で直した月）は書き換えません。
 * Version: 1.0.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ISHIDA_SDS_SOURCE = 'https://monshin.ishidahihuka.jp/monshin/intake-special-days.php';
const ISHIDA_SDS_OPTION = 'ishida_special_days_v1'; // WPCode の「特別診療日」のスニペットと同じ置き場所
const ISHIDA_SDS_LOG    = 'ishida_special_days_sync_log';
const ISHIDA_SDS_BACKUP = 'ishida_special_days_sync_backup';
const ISHIDA_SDS_HOOK   = 'ishida_special_days_sync_daily';

register_activation_hook(
	__FILE__,
	function () {
		if ( ! wp_next_scheduled( ISHIDA_SDS_HOOK ) ) {
			wp_schedule_event( time() + 60, 'daily', ISHIDA_SDS_HOOK );
		}
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( ISHIDA_SDS_HOOK );
	}
);

add_action(
	ISHIDA_SDS_HOOK,
	function () {
		ishida_sds_sync( false );
	}
);

/** 「2月11日（木）・23日（火）」の形にする */
function ishida_sds_format( array $dates ) {
	$week = array( '日', '月', '火', '水', '木', '金', '土' );
	$out  = array();
	foreach ( $dates as $i => $d ) {
		$t     = strtotime( $d . ' 12:00:00 UTC' );
		$day   = (int) gmdate( 'j', $t ) . '日（' . $week[ (int) gmdate( 'w', $t ) ] . '）';
		$out[] = 0 === $i ? (int) gmdate( 'n', $t ) . '月' . $day : $day;
	}
	return implode( '・', $out );
}

/** 予約システムから3か月分をもらい、新しく入る月だけ書く。$dry が true なら書かずに結果だけ返す */
function ishida_sds_sync( $dry ) {
	$res = wp_remote_get( ISHIDA_SDS_SOURCE, array( 'timeout' => 15 ) );
	if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
		return ishida_sds_log( array( 'ok' => false, 'error' => '予約システムから日付をもらえませんでした' ), $dry );
	}
	$data   = json_decode( wp_remote_retrieve_body( $res ), true );
	$months = is_array( $data ) && isset( $data['months'] ) && is_array( $data['months'] ) ? $data['months'] : array();
	if ( 3 !== count( $months ) ) {
		return ishida_sds_log( array( 'ok' => false, 'error' => '日付の形が違います' ), $dry );
	}

	$saved = get_option( ISHIDA_SDS_OPTION, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	$en       = array( 1 => 'JAN.', 'FEB.', 'MAR.', 'APR.', 'MAY', 'JUN.', 'JUL.', 'AUG.', 'SEP.', 'OCT.', 'NOV.', 'DEC.' );
	$existing = array();
	for ( $i = 1; $i <= 3; $i++ ) {
		$label = strtoupper( trim( (string) ( $saved[ 'month_' . $i . '_label' ] ?? '' ) ) );
		if ( '' !== $label ) {
			$existing[ $label ] = (string) ( $saved[ 'month_' . $i . '_dates' ] ?? '' );
		}
	}

	$labels = array();
	$nums   = array();
	foreach ( array_keys( $months ) as $ym ) {
		$m        = (int) substr( (string) $ym, 5, 2 );
		$labels[] = $en[ $m ] ?? '';
		$nums[]   = $m;
	}
	$current = array();
	for ( $i = 1; $i <= 3; $i++ ) {
		$current[] = strtoupper( trim( (string) ( $saved[ 'month_' . $i . '_label' ] ?? '' ) ) );
	}
	// 3か月の並びが同じなら何もしない（手で直した日付・見出し・注意書きを守る）
	if ( $current === $labels ) {
		return ishida_sds_log( array( 'ok' => true, 'changed' => false, 'months' => $labels ), $dry );
	}

	$next = $saved;
	$i    = 1;
	$added = array();
	foreach ( $months as $ym => $dates ) {
		$label = $labels[ $i - 1 ];
		$next[ 'month_' . $i . '_label' ] = $label;
		if ( array_key_exists( $label, $existing ) ) {
			$next[ 'month_' . $i . '_dates' ] = $existing[ $label ];
		} else {
			$clean = array_values( array_filter( (array) $dates, function ( $d ) {
				return is_string( $d ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d );
			} ) );
			$next[ 'month_' . $i . '_dates' ] = ishida_sds_format( $clean );
			$added[] = $label;
		}
		$i++;
	}
	// 見出しは日付が入っている月だけ（日付のない月はページに出ないため）
	$shown = array();
	for ( $k = 1; $k <= 3; $k++ ) {
		if ( '' !== trim( (string) $next[ 'month_' . $k . '_dates' ] ) ) {
			$shown[] = $nums[ $k - 1 ];
		}
	}
	$next['heading'] = implode( '/', $shown ? $shown : $nums ) . '月美容皮膚科';
	$next['note'] = (string) ( $saved['note'] ?? '' );

	if ( ! $dry ) {
		update_option( ISHIDA_SDS_BACKUP, array( 'at' => current_time( 'mysql' ), 'value' => $saved ), false );
		update_option( ISHIDA_SDS_OPTION, $next, false );
		do_action( 'litespeed_purge_all' ); // ページの控え（LiteSpeed Cache）を捨てて、すぐ表に出す
	}
	return ishida_sds_log( array( 'ok' => true, 'changed' => true, 'months' => $labels, 'added' => $added, 'value' => $next ), $dry );
}

function ishida_sds_log( array $result, $dry ) {
	$result['at']  = current_time( 'mysql' );
	$result['dry'] = (bool) $dry;
	if ( ! $dry ) {
		update_option( ISHIDA_SDS_LOG, $result, false );
	}
	return $result;
}

/** 管理者だけ：今の状態を見る・今すぐ動かす（dry=1 で書かずに確かめる）・1つ前に戻す */
add_action(
	'rest_api_init',
	function () {
		$admin = function () {
			return current_user_can( 'manage_options' );
		};
		register_rest_route(
			'ishida-special-days/v1',
			'/status',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => function () {
					return array(
						'value'  => get_option( ISHIDA_SDS_OPTION, array() ),
						'last'   => get_option( ISHIDA_SDS_LOG, null ),
						'backup' => get_option( ISHIDA_SDS_BACKUP, null ),
						'next'   => wp_next_scheduled( ISHIDA_SDS_HOOK ) ? gmdate( 'c', wp_next_scheduled( ISHIDA_SDS_HOOK ) ) : null,
					);
				},
			)
		);
		register_rest_route(
			'ishida-special-days/v1',
			'/sync',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => function ( WP_REST_Request $r ) {
					if ( ! wp_next_scheduled( ISHIDA_SDS_HOOK ) ) {
						wp_schedule_event( time() + 3600, 'daily', ISHIDA_SDS_HOOK );
					}
					return ishida_sds_sync( (bool) $r->get_param( 'dry' ) );
				},
			)
		);
		register_rest_route(
			'ishida-special-days/v1',
			'/undo',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => function () {
					$b = get_option( ISHIDA_SDS_BACKUP, null );
					if ( ! is_array( $b ) || ! isset( $b['value'] ) || ! is_array( $b['value'] ) ) {
						return array( 'ok' => false, 'error' => '戻す控えがありません' );
					}
					update_option( ISHIDA_SDS_OPTION, $b['value'], false );
					do_action( 'litespeed_purge_all' );
					return array( 'ok' => true, 'value' => $b['value'] );
				},
			)
		);
	}
);

/** 「設定 → 特別診療日」の画面に、自動で書いていることを出す */
add_action(
	'admin_notices',
	function () {
		if ( ! isset( $_GET['page'] ) || 'ishida-special-days' !== $_GET['page'] ) {
			return;
		}
		$last = get_option( ISHIDA_SDS_LOG, null );
		$text = '毎日1回、今月から3か月分を自動で書きます。月が替わったときに新しく入る月だけを祝日から書き、すでに載っている月（手で直した日付・注意書き）は書き換えません。';
		if ( is_array( $last ) && ! empty( $last['at'] ) ) {
			$text .= '（前回：' . $last['at'] . ( empty( $last['ok'] ) ? '・' . ( $last['error'] ?? '失敗' ) : '' ) . '）';
		}
		echo '<div class="notice notice-info"><p>' . esc_html( $text ) . '</p></div>';
	}
);

<?php
/**
 * 治療メニュー（service）を REST API から編集できるようにする
 * WPCode Lite > コードスニペット > 新規追加 > 「PHPスニペット」
 * 挿入方法：自動挿入／場所：どこでも実行（Run Everywhere）
 * 作業が終わったら、このスニペットを「無効」に戻してもかまいません。
 */
add_filter( 'register_post_type_args', function ( $args, $post_type ) {
	if ( 'service' === $post_type ) {
		$args['show_in_rest'] = true;
		$args['rest_base']    = 'service';
	}
	return $args;
}, 10, 2 );

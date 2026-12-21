# フィルロード（投稿1895）改修の下書き（2026-12-21）

本番のホームページはまだ書き換えていません。

## ファイル
- content_template.html … 本文の元原稿（画像の場所は __IMG__）
- build.py … 元原稿から下の4つを作るスクリプト
- content_final.html … 本番用の本文（画像は /wp-content/uploads/2026/12/ に置く前提）
- service_content_list_new.txt … 本文欄（service_content_list）にそのまま入れる値（リジュランと同じ1項目の形）
- custom_css_new.txt … リジュラン（2700）のカスタムCSSの postid-2700 を postid-1895 に変えただけのもの
- preview.html … 確認用（img/ の画像を使う）
- img/ … スライドから切り出した画像17枚

## 本番に反映するときの手順（了承後）
1. img/ の画像をメディアに追加する（2026/12 フォルダ）
2. 行5164（service_content_list）を service_content_list_new.txt に書き換える
3. 行6128（custom_css）を custom_css_new.txt に書き換える
4. テーマ欄の古い文章を表示から外す：行5205・5206（キャッチ）、5212・5213（おすすめリスト）、5214（説明文）。
   空にするのは危険なので、キー名を _old_ 付きに変えて非表示にする（中身は残す）
5. SEOタイトル（5215）・説明文（5216）は必要に応じて直す
バックアップは backups/2026-12-21_fillroad/ にある。

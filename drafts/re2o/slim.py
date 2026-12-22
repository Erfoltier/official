# リトゥオ・ジュブアセル（2096）前半の整理 ＋ 併用スキンケア追加 ＋ FAQを閉じた状態に（2026-12-22）
# 予約（#rj-reservation）より後の専門的な説明（ECM・ADM・試験データ）は触らない。
import re, sys
SRC = '../../backups/2026-12-22_re2o_slim/row_5981.txt'
raw = open(SRC, newline='').read()
m = re.match(r'(a:1:\{i:0;a:2:\{s:8:"headline";s:0:"";s:7:"content";)s:(\d+):"(.*)";\}\}$', raw, re.S)
assert m and int(m.group(2)) == len(m.group(3).encode())
c = m.group(3)
cut = c.find('<!-- ========================= ECM ========================= -->')
front, back = c[:cut].replace('\r\n', '\n'), c[cut:]

def rep(old, new, count=1):
    global front
    n = front.count(old)
    if n != count:
        sys.exit(f'見つかった数が違う({n}): {old[:80]!r}')
    front = front.replace(old, new)

def cut_between(start, end, new=''):
    """start から end の直前までを new に置き換える（どちらも1回だけ出ること）"""
    global front
    assert front.count(start) == 1 and front.count(end) >= 1, start[:60]
    i = front.find(start); j = front.find(end, i)
    assert j > i
    front = front[:i] + new + front[j:]

# 1. 冒頭の空白段落
rep('<div id="rj-top" class="rj-lp">\n\n&nbsp;\n\n', '<div id="rj-top" class="rj-lp">\n\n')

# 2. 目次：実際の並び順に合わせる（ECM・ADMは予約の後の専門的な説明なので最後へ）
toc_items = [
    ('rj-about', 'リトゥオ・ジュブアセルが担う肌育とは'),
    ('rj-concerns', 'このようなお悩みの方へ'),
    ('rj-re2o', 'Re2Oの特徴'),
    ('rj-juveacell', 'Juveacell 8％の特徴'),
    ('rj-difference', 'Re2OとJuveacellの違い'),
    ('rj-comparison', '他のスキンブースターとの違い'),
    ('rj-treatment', '当院の施術方法・回数・頻度'),
    ('rj-flow', '施術の流れ'),
    ('rj-downtime', 'ダウンタイム・アフターケア・リスク'),
    ('rj-skincare', 'おすすめの併用スキンケア'),
    ('rj-price', '料金'),
    ('rj-faq', 'よくある質問'),
    ('rj-reservation', 'LINE予約'),
    ('rj-ecm', 'ECM（細胞外マトリックス）とは'),
    ('rj-adm', 'ADM・mADMとは'),
    ('rj-data', '臨床研究・メーカー試験データ'),
]
toc = '<ol class="rj-toc__list">\n' + ''.join(
    f' \t<li class="rj-toc__item"><a href="#{a}">{t}</a></li>\n' for a, t in toc_items) + '</ol>'
cut_between('<ol class="rj-toc__list">', '</div>\n</div>\n</nav>', toc + '\n')

# 3. お悩み：6枚のカードを1つの箇条書きに（言葉は残す）
concerns = '''<ul class="rj-check-list rj-concern-list">
 \t<li><strong>毛穴・キメ</strong>：毛穴の目立ちや肌表面の粗さが気になる</li>
 \t<li><strong>ハリ・弾力</strong>：年齢とともに肌の弾力が低下し、疲れて見える</li>
 \t<li><strong>小ジワ</strong>：目元や頬などの細かなシワが気になる</li>
 \t<li><strong>ツヤ・乾燥</strong>：乾燥しやすく、化粧ノリや自然なツヤ感を改善したい</li>
 \t<li><strong>不自然なボリュームは避けたい</strong>：輪郭は変えずに、肌質だけを整えたい</li>
</ul>
<p class="rj-section-note">※適応や治療後の変化には個人差があります。診察時にお肌の状態を確認したうえでご提案します。</p>
'''
cut_between('<div class="rj-concerns-grid">', '</div>\n</section><!-- ========================= Mid CTA 1', concerns)

# 4. 序盤の予約案内（Mid CTA 1）を削除：直前に冒頭の予約ボタンがあり重複
cut_between('<section class="rj-mid-cta" aria-label="カウンセリング予約">', '</section><!-- =========================================================', '')
rep('</section><!-- ========================= Mid CTA 1 ========================= -->\n\n</section><!--', '</section><!--')

# 5. リトゥオの製剤特性：「7cc基本量」の囲みは施術方法の項と重複
cut_between('<div class="rj-key-message">\n<p class="rj-key-message__label">当院の施術</p>', '</div>\n</section><!-- ========================= Re2O manufacturing', '')
rep('</article></div>\n</div>\n</section><!-- ========================= Re2O manufacturing',
    '</article></div>\n</div>\n</section><!-- ========================= Re2O manufacturing', 1)

# 6. 製剤の選び方：中身のない前置きと、医師メッセージ（後の比較・診察の文と重複）を削除
cut_between('<div class="rj-prose">\n\nリトゥオとジュブアセルは、どちらか一方が', '<div class="rj-select-grid">', '')
cut_between('<div class="rj-doctor-message">\n<p class="rj-doctor-message__label">DOCTOR\'S MESSAGE</p>', '</div>\n</section><!-- ========================= Mid CTA 3', '')

# 7. 中盤の予約案内（Mid CTA 3）と「ページ上部へ戻る」を削除（Mid CTA 4 と最後の予約で足りる）
cut_between('<section class="rj-mid-cta" aria-label="LINEカウンセリング予約">\n<div class="rj-container">\n<div class="rj-mid-cta__inner">\n<div class="rj-mid-cta__content">\n<h2 class="rj-mid-cta__title">Re2OとJuveacell、',
            '<!-- ========================= Comparison with other skin boosters', '')
rep('</section><!-- ========================= Mid CTA 3 ========================= -->\n\n', '</section>\n')

# 8. 他のスキンブースターとの違い：決まり文句の3段落目を削除（SEO語を含む1・2段落目は残す）
rep('''<strong>ヒト真皮由来の製剤</strong>です。

製剤ごとに期待される役割や適した部位、
注入方法、治療間隔などが異なるため、
「どの製剤が最も優れているか」ではなく、
<strong>現在のお肌に何が適しているか</strong>を
診察して選択します。
''', '''<strong>ヒト真皮由来の製剤</strong>です。
''')

# 9. IMPORTANT の囲みを削除
cut_between('<section class="rj-section rj-section--soft" aria-labelledby="rj-no-ranking-title">', '<section id="rj-fillroad"', '')
rep('</section><!-- ========================= Not about superiority ========================= -->\n\n', '</section><!-- ========================= Fillroad PN add-on ========================= -->\n\n')

# 10. フィルロード追加プラン：見出しの下の言い換えと、抽象的な段落を短く
rep('<p class="rj-section-heading__lead">ECM製剤とPN製剤を組み合わせ、<br class="rj-pc-only" />複数の視点から肌質改善を考えるプランです。</p>\n\n', '')
rep('''一つの製剤へ多くを求めるのではなく、
肌状態やお悩みに応じて異なる製剤を組み合わせることで、
ハリ・たるみ毛穴・ちりめんじわなど、
複数のお悩みに対してより総合的な肌質改善を検討できます。''',
'''異なる製剤を組み合わせることで、ハリ・たるみ毛穴・ちりめんじわなど、複数のお悩みに対応しやすくなります。''')

# 11. 「なぜ7ccか」の3枚カードを、施術方法の項の短い文に統合
cut_between('<section class="rj-section rj-section--soft" aria-labelledby="rj-seven-cc-title">', '<section class="rj-section" aria-labelledby="rj-treatment-choice-title">', '')
rep('</section><!-- ========================= 7cc reason ========================= -->\n\n', '</section><!-- ========================= Treatment choice ========================= -->\n\n')
rep('''<strong>医師による施術(手打ちやカニューレ使用)</strong>から選択できます。
''', '''<strong>医師による施術(手打ちやカニューレ使用)</strong>から選択できます。

7ccは、額・頬・瞼周囲など顔全体へバランスよく行き渡らせ、お悩みの強い部位には多めに、皮膚の薄い部位には少量ずつ濃淡をつけて注入するための量です。実際の注入量や部位は、診察と施術方法によって調整します。
''')

# 12. 看護師／医師の選び方：「迷う場合は…」の囲みを1行に
cut_between('<div class="rj-doctor-message">\n<p class="rj-doctor-message__label">DOCTOR\'S ADVICE</p>', '</div>\n</section><!-- ========================= Recommended sessions',
            '<p class="rj-section-note">※ご予約時点で施術方法を決める必要はありません。迷う場合は診察時にご相談ください。</p>\n')

# 13. 1回施術と3回コース：言い換えのカード2枚を削除し、見出し下の文と施術間隔を残す
cut_between('<div class="rj-plan-grid">', '<strong>\n施術間隔・頻度</strong>', '')

# 14. 施術後の注意事項の下に「おすすめの併用スキンケア」を追加（リジュラン・フィルロードと同じ商品とリンク）
items = [
    ('https://simiclair.myshopify.com/products/zo-skin-health-193481013', 'https://cdn.shopify.com/s/files/1/0863/2591/9988/files/zo-ivory-193481013.png?v=1794632689&amp;width=600', 'デイリーPD'),
    ('https://simiclair.myshopify.com/products/zo-skin-health-193481159', 'https://cdn.shopify.com/s/files/1/0863/2591/9988/files/skin-rds-clean.png?v=1795072663&amp;width=600', 'スキンブライセラムRDS 0.3'),
    ('https://simiclair.myshopify.com/products/zo-skin-health-934500', 'https://cdn.shopify.com/s/files/1/0863/2591/9988/files/w-rds-clean.png?v=1795072969&amp;width=600', 'WテクスチャーリペアRDS 0.3'),
    ('https://simiclair.myshopify.com/products/zo-skin-health-193481021', 'https://cdn.shopify.com/s/files/1/0863/2591/9988/files/zo-ivory-193481021.png?v=1794632690&amp;width=600', 'Gファクターセラム'),
    ('https://simiclair.myshopify.com/products/zo-skin-health-193481020', 'https://cdn.shopify.com/s/files/1/0863/2591/9988/files/zo-ivory-193481020.png?v=1794632689&amp;width=600', 'ファーミングセラム'),
    ('https://simiclair.myshopify.com/products/zo-skin-health-per-%E3%82%A2%E3%82%A4%E3%82%B3%E3%83%B3%E3%82%BB%E3%83%B3%E3%83%88%E3%83%AC%E3%83%BC%E3%83%88', 'https://cdn.shopify.com/s/files/1/0863/2591/9988/files/simiclair-per-eye-final.jpg?v=1795311110&amp;width=600', 'PER アイコンセントレート（アイクリーム）'),
]
A = 'display:flex;flex-direction:column;gap:.5em;align-items:center;text-align:center;min-width:0;color:#0018a8;text-decoration:underline;text-underline-offset:.2em;line-height:1.45'
IMG = 'display:block;width:100%;height:auto;aspect-ratio:1;object-fit:contain'
grid = '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(135px,45%),1fr));gap:1em .8em">' + ''.join(
    f'<a href="{h}" target="_blank" rel="noopener" style="{A}"><img src="{s}" alt="" width="600" height="600" loading="lazy" style="{IMG}" /><span>{t}</span></a>' for h, s, t in items) + '</div>'
skincare = f'''<!-- ========================= Skincare ========================= -->

<section id="rj-skincare" class="rj-section" aria-labelledby="rj-skincare-title">
<div class="rj-container"><header class="rj-section-heading">
<p class="rj-section-heading__en">SKINCARE</p>

<h2 id="rj-skincare-title" class="rj-section-heading__title">おすすめの<br class="rj-sp-only" />併用スキンケア</h2>
</header>
<p>ゼオスキンの各製品を押すと、オンラインショップ「シミクレール」で詳細をご覧いただけます。施術後に使用を再開する時期は、診察時にご相談ください。</p>
{grid}
</div>
</section>'''
rep('</section><!-- ========================= Risks and adverse events ========================= -->',
    '</section>' + skincare + '<!-- ========================= Risks and adverse events ========================= -->')

# 15. よくある質問：初めは閉じた状態に（文章はそのまま残るのでSEOには影響しない）
n = front.count('<details class="rj-faq-item" open="open">')
assert n == 15, n
front = front.replace('<details class="rj-faq-item" open="open">', '<details class="rj-faq-item">')

# 16. 最後の予約ボタンのリンク先が「【LINE予約URL】」のままだったのを修正
rep('href="【LINE予約URL】"', 'href="https://lin.ee/OFlfdeH"')

new = front.replace('\n', '\r\n') + back
open('service_content_list_slim.txt', 'w', newline='').write(m.group(1) + 's:%d:"%s";}}' % (len(new.encode()), new))
open('content_slim.html', 'w').write(new)
print('前半', len(c[:cut]), '→', len(front), '／ 後半は変更なし', back == c[cut:])

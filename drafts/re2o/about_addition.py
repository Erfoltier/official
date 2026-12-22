# リトゥオ・ジュブアセル（2096）「肌育とは」段落への追記。元の4段落の文章は一字も変えない。
import json,re
src=open('../../backups/2026-12-22_re2o/row_5981.txt',newline='').read()
P1='顔の皮膚の厚さは表皮約0.2mm、真皮約2mmなので、肌のハリ・小じわ・たるみ毛穴など肌質には、表皮ではなく真皮の質の良し悪しの方が圧倒的に大きく影響します。'
P2='なので真皮を改善したいのですが、'
assert src.count(P1)==1 and src.count(P2)==1
FIG='<figure style="margin:1.6em 0;text-align:center"><img src="{src}" alt="{alt}" width="{w}" height="{h}" loading="lazy" style="width:100%;height:auto;border-radius:12px" /><figcaption style="font-size:.85em;margin-top:.5em;line-height:1.7">{cap}</figcaption></figure>'
U='https://ishidahihuka.jp/wp-content/uploads/2026/12/'
add_after_p1 = '\n\n' + FIG.format(src=U+'skin-section-scaled.jpg',alt='皮膚の断面図：表皮・真皮・皮下脂肪と、毛穴・皮脂腺・汗腺・メラノサイト',w=2560,h=1811,
 cap='図1　皮膚の断面。表皮の下に厚い真皮があり、その中を網目状の線維（コラーゲンなど）が埋めています。※わかりやすくするためのイメージ図です') + '''

真皮の中では、<strong>線維芽細胞（せんいがさいぼう）</strong>という細胞が、コラーゲンやエラスチン、ヒアルロン酸などをつくり出し、網の目のような肌の「土台」を保っています。若い肌は、このコラーゲンの網がぎっしりと詰まっているため、内側から押し返すようなハリがあり、毛穴のまわりもしっかり支えられています。

<strong>真皮は、加齢と紫外線で衰えていきます</strong>

① 加齢：年齢を重ねると線維芽細胞の数が減り、働きも弱くなります。コラーゲンはつくり直されることをくり返していますが、つくる量が分解されるペースに追いつかなくなり、真皮は年々うすく、すかすかになっていきます。

② 紫外線（光老化）：紫外線、とくに波長の長いUVAは真皮まで届き、コラーゲンを分解する酵素を増やします。さらに、弾力を生む弾性線維が変性してかたまりのように残ります。日に当たりにくい二の腕の内側の皮膚が、同じ年齢でも顔よりハリを保っていることが多いのはこのためです。

''' + FIG.format(src=U+'dermis-uv-scaled.jpg',alt='加齢と紫外線による真皮の変化：ハリのある肌と光老化が進んだ肌のコラーゲンと弾性線維の比較図',w=2560,h=1811,
 cap='図2　加齢と紫外線による真皮の変化。左はハリのある肌、右は光老化が進んだ肌です。白いコラーゲンの束が減って細くなり、黄色の弾性線維が変性してかたまりになっています。※わかりやすくするためのイメージ図です') + '''

<strong>真皮の衰えは、見た目のこんな変化として表れます</strong>
<ul>
 	<li><strong>ちりめんじわ</strong>：支えがうすくなった肌は「厚手の布」から「うすい和紙」のような状態になり、笑ったときや乾燥したときに細かく浅いしわが寄りやすく、残りやすくなります。</li>
 	<li><strong>たるみ毛穴</strong>：毛穴のまわりの支えがゆるみ、丸かった毛穴が下に引っぱられて縦長・しずく型に広がり、線のようにつながって見えます。</li>
 	<li><strong>ハリ・キメの低下</strong>：内側から押し返す力が弱まり、キメが乱れ、メイクのノリが悪くなったと感じやすくなります。</li>
 	<li><strong>くすみ</strong>：真皮を通る毛細血管の支えも弱まって血管が広がりやすくなり、そのまわりで続く炎症の信号が色素細胞（メラノサイト）を刺激して、メラニンが増えることがあります。</li>
</ul>
''' + FIG.format(src=U+'rejuran-collagen-capillary.webp',alt='コラーゲンの減少で血管の支えが弱まり、毛細血管が広がりやすくなる。周囲の炎症に伴う信号が表皮のメラノサイトに届き、メラニンが増えるまでの皮膚断面図。',w=1600,h=976,
 cap='図3　コラーゲンが減ると毛細血管が広がりやすくなり、まわりの炎症の信号がメラノサイトに届いて、くすみにつながります。※わかりやすくするためのイメージ図です').replace('margin:1.6em 0','margin:1.6em auto;max-width:680px') + '\n'
new=src.replace(P1,P1+add_after_p1,1)
# シリアライズの長さを直す（content は1項目のみ）
m=re.match(r'(a:1:\{i:0;a:2:\{s:8:"headline";s:0:"";s:7:"content";)s:(\d+):"(.*)";\}\}$',new,re.S)
assert m
content=m.group(3)
new=m.group(1)+'s:%d:"%s";}}'%(len(content.encode()),content)
open('service_content_list_new.txt','w',newline='').write(new)
open('about_added_html.txt','w').write(add_after_p1)
print('ok',len(src),len(new))

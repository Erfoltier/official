# フィルロード下書きの組み立て：content_template.html → 本番用本文・シリアライズ値・CSS・プレビュー
import re,json
t=open('content_template.html').read()
faq=re.findall(r'<summary>(.*?)</summary><p>\s*(.*?)</p>',t,re.S)
ld={"@context":"https://schema.org","@type":"FAQPage","@id":"https://ishidahihuka.jp/service/fillroad/#faq",
 "mainEntity":[{"@type":"Question","name":q,"acceptedAnswer":{"@type":"Answer","text":re.sub('<[^>]+>','',a).strip()}} for q,a in faq]}
full=t+'<script type="application/ld+json">\n'+json.dumps(ld,ensure_ascii=False,indent=1)+'\n</script>'
final=full.replace('__IMG__','https://ishidahihuka.jp/wp-content/uploads/2026/12')
open('content_final.html','w').write(final)
def s(x): return 's:%d:"%s";'%(len(x.encode()),x)
open('service_content_list_new.txt','w').write('a:1:{i:0;a:2:{'+s('headline')+s('')+s('content')+s(final)+'}}')
css=open('../../backups/2026-12-21_fillroad/row_9523.txt').read()
css=css.replace('postid-2700','postid-1895').replace('/* リジュランヒーラー：','/* フィルロード（リジュラン2700と同じCSS）：',1)
open('custom_css_new.txt','w').write(css)
p=open('/tmp/claude-0/s/998132953256/scratchpad/rejuran.html').read()
i=p.find('<article class="itn itn-pastel">'); j=p.find('</script>',p.find('application/ld+json',i))+9
p=p[:i]+full.replace('__IMG__','img')+p[j:]
p=p.replace('postid-2700','postid-1895')
p=re.sub(r'<title>.*?</title>','<title>【下書きプレビュー】フィルロード｜いしだ皮フ科</title>',p,flags=re.S)
k=p.find('class="cf_content_list"')
p=p[:k].replace('リジュランヒーラー｜PN肌育注射（サーモン注射）｜埼玉・大宮','フィルロード　韓国発肌育注射【痛みの少ないリジュラン】スキンブースター')+p[k:]
open('preview.html','w').write(p)
print(len(faq),len(final),len(css))

# 文中の手打ち改行（表示では<br>になり、1行が短くなる）をつなぐ。文字は1文字も増減させない。
# 見出し(h1〜h3)・ヒーロー・表・目次の中の改行は意図的なので残す。
import re, sys
SRC = '../../backups/2026-12-22_re2o_lines/row_5981.txt'
raw = open(SRC, newline='').read()
m = re.match(r'(a:1:\{i:0;a:2:\{s:8:"headline";s:0:"";s:7:"content";)s:(\d+):"(.*)";\}\}$', raw, re.S)
assert m and int(m.group(2)) == len(m.group(3).encode())
c = m.group(3)

# 触らない範囲
protect = []
for pat in [r'<section class="rj-hero".*?</section>', r'<h[1-3][^>]*>.*?</h[1-3]>', r'<table.*?</table>',
            r'<nav class="rj-toc".*?</nav>', r'<script.*?</script>', r'<style.*?</style>']:
    for mm in re.finditer(pat, c, re.S):
        protect.append((mm.start(), mm.end()))
def protected(i):
    return any(a <= i < b for a, b in protect)

BLOCK = r'(?:p|div|section|header|nav|h[1-6]|ul|ol|li|table|thead|tbody|tr|th|td|figure|figcaption|article|details|summary|aside|img|!--)'
out = []; i = 0; joined = 0
# 1つだけの改行（空行ではない）を探す
for mm in re.finditer(r'(?<![\r\n])(?:\r\n|\n)(?![\r\n])', c):
    s, e = mm.start(), mm.end()
    if protected(s):
        continue
    before = c[:s].rstrip(' \t')
    after = c[e:].lstrip(' \t')
    prev_tag = re.search(r'<(/?)' + BLOCK + r'\b[^>]*>$', before)
    next_tag = re.match(r'</?' + BLOCK + r'\b', after)
    if prev_tag or next_tag or before.endswith('/>') and re.search(r'<img[^>]*/>$', before):
        continue
    if not before or before.endswith('\n'):
        continue
    # 英数字どうしの間だけ空白を入れる
    sep = ' ' if re.match(r'[A-Za-z0-9]', before[-1]) and re.match(r'[A-Za-z0-9]', after[:1] or ' ') else ''
    out.append(c[i:s]); out.append(sep); i = e; joined += 1
out.append(c[i:])
new = ''.join(out)
# 確認：改行と空白以外の文字は同じ
strip = lambda t: re.sub(r'\s', '', t)
assert strip(new) == strip(c)
open('service_content_list_lines.txt', 'w', newline='').write(m.group(1) + 's:%d:"%s";}}' % (len(new.encode()), new))
print('つないだ改行', joined)

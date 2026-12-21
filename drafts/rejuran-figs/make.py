import random, math
F="font-family:'IPAPGothic','IPAGothic',sans-serif"
def wavy(x0,y0,length,amp,freq,ang,seg=24,rnd=None):
    pts=[]
    for i in range(seg+1):
        t=i/seg; dx=t*length; dy=amp*math.sin(t*freq*2*math.pi+rnd.random()*0.3)
        x=x0+dx*math.cos(ang)-dy*math.sin(ang); y=y0+dx*math.sin(ang)+dy*math.cos(ang); pts.append((x,y))
    d="M%.1f,%.1f "%pts[0]+" ".join("L%.1f,%.1f"%p for p in pts[1:]); return d

# ---------- 図1 皮膚の模式図 ----------
def fig1():
    r=random.Random(3); W,H=1200,900
    s=[f'<svg xmlns="http://www.w3.org/2000/svg" width="{W}" height="{H}" viewBox="0 0 {W} {H}">',
       f'<rect width="{W}" height="{H}" fill="#fffafc"/>',
       f'<text x="40" y="58" style="{F};font-size:34px;font-weight:bold" fill="#4a3a4f">皮膚の断面（模式図）</text>']
    X0,X1=60,880
    # epidermis
    s.append(f'<path d="M{X0},150 '+' '.join(f'Q{X0+40*i+20},{140 if i%2 else 160} {X0+40*(i+1)},150' for i in range(int((X1-X0)/40)))+f' L{X1},190 L{X0},190 Z" fill="#f6d3c4" stroke="#d9a48f" stroke-width="2"/>')
    for i in range(70):
        x=X0+10+r.random()*(X1-X0-20); y=158+r.random()*26
        s.append(f'<ellipse cx="{x:.0f}" cy="{y:.0f}" rx="7" ry="5" fill="#e9b5a2" stroke="#d59c86"/>')
    # dermis
    s.append(f'<defs><clipPath id="dm"><rect x="{X0}" y="190" width="{X1-X0}" height="380"/></clipPath></defs>')
    s.append(f'<rect x="{X0}" y="190" width="{X1-X0}" height="380" fill="#fde9ee" stroke="#e8b9c6" stroke-width="2"/><g clip-path="url(#dm)">')
    for i in range(110):
        x=X0+r.random()*(X1-X0-120); y=205+r.random()*340; L=60+r.random()*110; a=(r.random()-.5)*0.6
        s.append(f'<path d="{wavy(x,y,L,4+r.random()*4,1.5+r.random(),a,rnd=r)}" stroke="#e58aa3" stroke-width="{5+r.random()*4:.1f}" fill="none" stroke-linecap="round" opacity=".85"/>')
    for i in range(30):
        x=X0+r.random()*(X1-X0-100); y=210+r.random()*330
        s.append(f'<path d="{wavy(x,y,70+r.random()*60,6,3,(r.random()-.5)*1.2,rnd=r)}" stroke="#f2c14e" stroke-width="2.2" fill="none" opacity=".9"/>')
    for i in range(16):
        x=X0+40+r.random()*(X1-X0-80); y=220+r.random()*320; a=r.random()*40-20
        s.append(f'<g transform="translate({x:.0f},{y:.0f}) rotate({a:.0f})"><ellipse rx="20" ry="7" fill="#b48ad6" stroke="#7d58a6" stroke-width="1.5"/><ellipse rx="7" ry="3.5" fill="#5e3b86"/></g>')
    s.append('</g>')
    # subcutis
    s.append(f'<rect x="{X0}" y="570" width="{X1-X0}" height="150" fill="#fff4d6" stroke="#ead9a8" stroke-width="2"/>')
    for i in range(14):
        x=X0+35+(i%7)*115+r.random()*20; y=605+(i//7)*65
        s.append(f'<ellipse cx="{x:.0f}" cy="{y:.0f}" rx="52" ry="28" fill="#ffeebf" stroke="#e2cc8a" stroke-width="2"/>')
    # labels
    def lab(y,t1,t2,c):
        s.append(f'<line x1="{X1+8}" y1="{y}" x2="{X1+40}" y2="{y}" stroke="{c}" stroke-width="3"/>')
        s.append(f'<text x="{X1+50}" y="{y+2}" style="{F};font-size:28px;font-weight:bold" fill="{c}">{t1}</text>')
        s.append(f'<text x="{X1+50}" y="{y+36}" style="{F};font-size:21px" fill="#5b4b5f">{t2}</text>')
    lab(170,"表皮","厚さ 約0.2mm","#c0715a"); lab(330,"真皮","厚さ 約2mm","#c2496d"); lab(640,"皮下組織","脂肪など","#a68a2e")
    # legend
    ly=H-0
    leg=[("#e58aa3","コラーゲン線維（真皮の大部分を占める“土台”）","line"),("#f2c14e","弾性線維（エラスチン）","line"),("#b48ad6","線維芽細胞（コラーゲンをつくる細胞）","cell")]
    s.append(f'<rect x="{X0}" y="745" width="{W-2*X0}" height="100" rx="14" fill="#ffffff" stroke="#ead3dc"/>')
    for i,(c,t,k) in enumerate(leg):
        y=790; X1o=X1; X1=X0-20+i*360
        if k=="line": s.append(f'<path d="M{X1+38},{y} q12,-10 24,0 t24,0" stroke="{c}" stroke-width="6" fill="none" stroke-linecap="round"/>')
        else: s.append(f'<ellipse cx="{X1+62}" cy="{y}" rx="20" ry="7" fill="#b48ad6" stroke="#7d58a6"/><ellipse cx="{X1+62}" cy="{y}" rx="7" ry="3.5" fill="#5e3b86"/>')
        words=t.split("（")
        s.append(f'<text x="{X1+96}" y="{y-4}" style="{F};font-size:19px;font-weight:bold" fill="#4a3a4f">{words[0]}</text>')
        if len(words)>1: s.append(f'<text x="{X1+96}" y="{y+22}" style="{F};font-size:15px" fill="#6a5a6e">（{words[1]}</text>')
        X1=X1o
    s.append(f'<text x="{W-40}" y="{H-14}" text-anchor="end" style="{F};font-size:16px" fill="#9a8a9e">※わかりやすくするためのイメージ図です</text>')
    s.append('</svg>'); return "\n".join(s)

# ---------- 図2/3 組織のイメージ ----------
def tissue(dense):
    r=random.Random(11 if dense else 29); W,H=900,690
    s=[f'<svg xmlns="http://www.w3.org/2000/svg" width="{W}" height="{H}" viewBox="0 0 {W} {H}">',
       f'<rect width="{W}" height="{H}" fill="#ffffff"/>']
    top=110 if not dense else 70
    s.append(f'<defs><clipPath id="c"><rect x="40" y="{top}" width="{W-80}" height="{H-top-130}" rx="18"/></clipPath></defs>')
    s.append(f'<rect x="40" y="{top}" width="{W-80}" height="{H-top-130}" rx="18" fill="{"#fbe3ec" if dense else "#fdf3f6"}" stroke="#e7c3d0" stroke-width="2"/>')
    s.append('<g clip-path="url(#c)">')
    if dense:
        for i in range(260):
            x=20+r.random()*(W-40)-80; y=top+r.random()*(H-top-130); L=120+r.random()*200; a=(r.random()-.5)*0.35
            s.append(f'<path d="{wavy(x,y,L,5+r.random()*5,1.2+r.random(),a,rnd=r)}" stroke="{r.choice(["#d9577f","#e06a8d","#cf4b74","#e47b98"])}" stroke-width="{7+r.random()*6:.1f}" fill="none" stroke-linecap="round" opacity=".9"/>')
        nuc=26
    else:
        # solar elastosis clumps
        for i in range(9):
            x=60+r.random()*(W-120); y=top+40+r.random()*(H-top-180)
            s.append(f'<ellipse cx="{x:.0f}" cy="{y:.0f}" rx="{40+r.random()*45:.0f}" ry="{18+r.random()*22:.0f}" fill="#b9b2c9" opacity=".55"/>')
        for i in range(70):
            x=20+r.random()*(W-40)-40; y=top+r.random()*(H-top-130); L=25+r.random()*90; a=(r.random()-.5)*1.4
            s.append(f'<path d="{wavy(x,y,L,3+r.random()*3,1+r.random(),a,rnd=r)}" stroke="{r.choice(["#e9a2b7","#eeb3c4","#e58fa9"])}" stroke-width="{2.5+r.random()*3:.1f}" fill="none" stroke-linecap="round" opacity=".85"/>')
        nuc=9
    for i in range(nuc):
        x=70+r.random()*(W-140); y=top+25+r.random()*(H-top-140); a=r.random()*30-15
        s.append(f'<g transform="translate({x:.0f},{y:.0f}) rotate({a:.0f})"><ellipse rx="{15 if dense else 11}" ry="{5 if dense else 4}" fill="#6b3f96" opacity=".85"/></g>')
    s.append('</g>')
    if dense:
        s.append(f'<text x="40" y="48" style="{F};font-size:32px;font-weight:bold" fill="#b03a62">若い肌：コラーゲンがぎっしり密</text>')
        notes=["太いコラーゲン線維がすき間なく並ぶ","線維芽細胞が多く、よく働いている","→ 内側から押し返すハリがある"]
    else:
        for i in range(5):
            x=90+i*115
            s.append(f'<path d="M{x},12 l-26,60" stroke="#f0a020" stroke-width="5" stroke-linecap="round"/><path d="M{x-26},72 l-2,-20 l16,8 z" fill="#f0a020"/>')
        s.append(f'<text x="{W-40}" y="44" text-anchor="end" style="{F};font-size:24px;font-weight:bold" fill="#d98200">紫外線（光老化）</text>')
        s.append(f'<text x="40" y="100" style="{F};font-size:30px;font-weight:bold" fill="#6b5a7a">加齢＋紫外線：コラーゲンがすかすか</text>')
        notes=["コラーゲン線維が細く、ちぎれて減っている","線維芽細胞が減り、働きも低下","灰色の部分：紫外線で傷んだ変性した線維（日光弾性線維症）"]
    for i,t in enumerate(notes):
        s.append(f'<text x="50" y="{H-48+i*0}" style="{F};font-size:1px" fill="#fff"> </text>')
    ny=H-82
    s.append(f'<text x="44" y="{ny}" style="{F};font-size:19px" fill="#4a3a4f">・{notes[0]}　・{notes[1]}</text>')
    s.append(f'<text x="44" y="{ny+28}" style="{F};font-size:19px" fill="#4a3a4f">・{notes[2]}</text>')
    s.append(f'<text x="{W-40}" y="{H-8}" text-anchor="end" style="{F};font-size:14px" fill="#9a8a9e">※顕微鏡写真ではなく、染色標本をもとにしたイメージ図です</text>')
    s.append('</svg>'); return "\n".join(s)
open('fig1.svg','w').write(fig1()); open('fig2.svg','w').write(tissue(True)); open('fig3.svg','w').write(tissue(False))

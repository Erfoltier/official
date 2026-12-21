/*
 * いしだ皮フ科「気になることを何でも検索」v4.7.2
 * WPCode・JavaScriptスニペット用（<script>タグ不要）
 */
const ishidaSiteGuideBoot = () => {
  'use strict';

  const ROOT_ID = 'ishida-site-guide-search';
  const STYLE_ID = `${ROOT_ID}-style`;
  const RESULT_LIMIT = 5;
  const CACHE_TTL = 30 * 60 * 1000;
  const requestCache = new Map();
  const APPROVED_BANNER = 'data:application/octet-stream;base64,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';

  document.getElementById(ROOT_ID)?.remove();
  document.getElementById(STYLE_ID)?.remove();

  const normalize = value => String(value || '')
    .normalize('NFKC')
    .toLowerCase()
    .replace(/&amp;|&#038;/g, '&')
    .replace(/[\s　・、。,.!?！？()（）「」『』【】〈〉<>／/\-_]/g, '')
    .replace(/(?:が|を|に|へ|で|と|は|も|の|です|ます|したい|ほしい|欲しい|気になる|について)$/g, '');

  const cleanText = value => {
    const holder = document.createElement('div');
    holder.innerHTML = String(value || '');
    return (holder.textContent || '').replace(/\s+/g, ' ').replace(/…+/g, '…').trim();
  };

  const bigrams = value => {
    const text = normalize(value);
    if (!text) return [];
    if (text.length === 1) return [text];
    return Array.from({ length: text.length - 1 }, (_, index) => text.slice(index, index + 2));
  };

  const diceSimilarity = (left, right) => {
    const a = bigrams(left);
    const b = bigrams(right);
    if (!a.length || !b.length) return 0;
    const counts = new Map();
    a.forEach(part => counts.set(part, (counts.get(part) || 0) + 1));
    let overlap = 0;
    b.forEach(part => {
      const count = counts.get(part) || 0;
      if (count > 0) {
        overlap += 1;
        counts.set(part, count - 1);
      }
    });
    return (2 * overlap) / (a.length + b.length);
  };

  const intents = [

    {
      id: 'cancellation-policy',
      label: 'キャンセル・日程変更の料金規定',
      terms: ['キャンセル', '予約キャンセル', '日程変更', '予約変更', 'キャンセル料', 'キャンセル料金', '無断キャンセル'],
      searches: ['キャンセル', 'ご来院時のお願い'],
      suppressResults: true,
      answer: 'キャンセル・日程変更は、前々日の14時まで無料です。前々日14時～前日は施術料金の20％（施術予定メニューが決まっていない方は3,000円）、当日は施術料金の50％（施術予定メニューが決まっていない方は8,000円）です。コース契約中の方は当日キャンセルで1回分消化となります。悪質なキャンセルや無断キャンセルは次回以降のご予約をお断りします。キャンセル料は次回来院時にお支払いください。'
    },
    {
      id: 'insurance-milium',
      label: '稗粒腫は保険診療でご相談ください',
      terms: ['稗粒腫', 'はいりゅうしゅ', 'ひりゅうしゅ', 'はいりゅう腫', 'ひりゅう腫', 'ミリウム', 'milium', 'milia', '目元の白いぶつぶつ', '目の周りの白いぶつぶつ'],
      searches: ['保険診療'],
      suppressResults: true,
      answer: '恐れ入りますが本ご相談内容は保険診療での取り扱いとなりますので、水曜日以外の保険診療（予約不可、当日受付番号順）をご受診ください。杉原医師の保険診察（月・火・木）をご希望される場合は、受付時に杉原医師を指名してください。こちらは美容皮膚科用の特設サイトですので、保険診療の内容やご相談は直接ご来院時にご質問ください。保険診療の営業日に関するご質問は048-687-4112にお願いいたします。'
    },
    {
      id: 'insurance-seborrheic-keratosis',
      label: '脂漏性角化症・老人性いぼのご案内',
      terms: ['脂漏性角化症', 'しろうせいかくかしょう', '脂漏性角化', 'しろう性角化症', '脂漏性疣贅', '老人性いぼ', '老人性イボ', '老人性のいぼ', '老人性のイボ', '年寄りいぼ', '年寄りイボ', '首いぼ', '首イボ', 'seborrheic keratosis'],
      searches: ['脂漏性角化症', '老人性いぼ'],
      suppressResults: true,
      answer: '顔や首などの老人性のいぼは保険適用になります。明らかに大きく出っ張っているものは保険で取れます。ただし、数が多い場合は一度にすべて取ることはできず、何回か通院が必要です。また、美容レベルの極度に細かいオーダーはお断りすることがあります。1回ごとのいぼ除去料金は、健康保険3割負担であれば1,000円未満です。保険診療は水曜日以外、予約不可・当日受付番号順です。明らかに美容レベルのものまで細かくきれいに、一度の来院ですべて取りたい場合は、水曜日の予約制による自費診療となります。その場合は「首または顔すべてまとめ取り」で、シミの全顔まとめ取りと同じ55,000円です。首または顔について、0.5mmなど極小のものを除き、明らかに目視できて取れるものはすべて行います。首と顔の両方を行う場合は110,000円です。'
    },
    {
      id: 'insurance-general-dermatology', strictTerms: true,
      label: '保険診療でご相談ください',
      terms: ['アトピー', 'アトピー性皮膚炎', '湿疹', '皮膚炎', '蕁麻疹', 'じんましん', '水虫', '白癬', '爪水虫', '爪白癬', 'たむし', '皮膚カンジダ', '帯状疱疹', '帯状疱疹後神経痛', 'ヘルペス', '単純疱疹', 'とびひ', '伝染性膿痂疹', '水いぼ', '伝染性軟属腫', '尋常性疣贅', 'ウイルス性いぼ', '円形脱毛症', '乾癬', '掌蹠膿疱症', '虫刺され', '虫さされ', 'かぶれ', '接触皮膚炎', 'やけど', '熱傷', '粉瘤', 'おでき', '毛嚢炎', '毛包炎', '蜂窩織炎', 'しもやけ', '凍瘡', '魚の目', 'ウオノメ', '鶏眼', 'たこ', '胼胝', '陥入爪', '巻き爪', '爪周囲炎', '皮膚腫瘍', '皮膚のかゆみ', '皮膚がかゆい'],
      searches: ['保険診療'],
      suppressResults: true,
      answer: '恐れ入りますが本ご相談内容は保険診療での取り扱いとなりますので、水曜日以外の保険診療（予約不可、当日受付番号順）をご受診ください。杉原医師の保険診察（月・火・木）をご希望される場合は、受付時に杉原医師を指名してください。こちらは美容皮膚科用の特設サイトですので、保険診療の内容やご相談は直接ご来院時にご質問ください。保険診療の営業日に関するご質問は048-687-4112にお願いいたします。'
    },
    {
      id: 'children',
      label: '小さなお子様をお連れになる場合',
      terms: ['子連れ', '子供連れ', '子ども連れ', '子供と一緒', '子どもと一緒', '赤ちゃん', '乳幼児', 'ベビーカー', '託児', '子供を連れて', '子どもを連れて', '子供同伴', '子ども同伴', '付き添い'],
      searches: ['子連れ', 'ご来院時のお願い'],
      answer: 'お子様の管理は患者様の自己責任となります。直視できないレーザーを使用する可能性や安全のため、施術時はお子様はカーテンの向こうや別室にいて頂く必要がございます。受付スタッフの目の届くところにベビーカーを置く事は可能ですが、スタッフにも業務がありますため付きっ切りで見る事はできず、万が一起きたケガや事故に対して管理責任は負いかねますのでご了承下さい。'
    },
    {
      id: 'brightness',
      terms: ['透明感', '透明感がほしい', '透明感を出したい', '顔のくすみ', '肌のくすみ', 'くすんで見える', '顔が暗い', '肌が暗い', 'どんより', 'トーンアップ', '明るい肌', '美白'],
      searches: ['くすみ', '透明感', '美白']
    },
    {
      id: 'skinbooster',
      terms: ['肌育', '肌育注射', 'スキンブースター', '水光注射', '美肌注射', 'リジュラン'],
      searches: ['肌育注射', 'スキンブースター']
    },
    {
      id: 'access',
      terms: ['アクセス', '行き方', '場所', '住所', '駅から', '最寄駅', '東大宮駅', '電車'],
      searches: ['アクセス', '東大宮駅']
    },
    {
      id: 'parking',
      terms: ['駐車場', '駐車', '車で', '車を停める', 'パーキング'],
      searches: ['駐車場', 'アクセス']
    },
    {
      id: 'hours',
      terms: ['診療時間', '受付時間', '何時', '営業時間', '診療日', '休診', '水曜日', '祝日'],
      searches: ['診療時間', '診療日']
    },
    {
      id: 'reservation',
      terms: ['予約', '予約方法', '予約時間', '待ち時間', '時間通り', '遅刻', 'キャンセル', '変更'],
      searches: ['予約', 'ご来院時のお願い']
    },
    {
      id: 'price',
      terms: ['料金', '価格', '値段', '費用', 'いくら', '支払い', '診察料', '初診料', '再診料'],
      searches: ['料金', '診察料']
    },
    {
      id: 'contact',
      terms: ['問い合わせ', '相談', 'line', 'ライン', 'メール', '電話', '連絡'],
      searches: ['問い合わせ', '予約']
    }
  ];

  const zeoProducts = [
    {
      id: 'hydrating-cleanser', label: 'ハイドレーティングクレンザー',
      terms: ['ハイドレーティングクレンザー', 'ハイドレーティング クレンザー', 'ハイドレーティング洗顔'],
      answer: '普通肌～乾燥肌向けのクリーム状洗顔料です。朝・夜、顔を濡らしてから適量をなじませ、やさしく洗い流します。強くこすらないでください。'
    },
    {
      id: 'exfoliating-cleanser', label: 'エクスフォリエーティングクレンザー',
      terms: ['エクスフォリエーティングクレンザー', 'エクスフォリエーティング クレンザー', 'エクスフォリエーティング洗顔'],
      answer: '毛穴詰まりや古い角質を除去し、次に使う美容液がなじみやすい肌へ整えるジェル洗顔料です。顔を濡らし、約2cmを泡立てずになじませて3～5分洗い、十分にすすぎます。レチノールは含まず、通常は休薬不要・皮むけなしの製品です。'
    },
    {
      id: 'polish', label: 'エクスフォリエーティングポリッシュ',
      terms: ['エクスフォリエーティングポリッシュ', 'エクスフォリエーティング ポリッシュ', 'ポリッシュ', 'ゼオのスクラブ'],
      answer: '毛穴詰まりや古い角質を除去する医療機関専用ポリッシュです。クレンザー後の2回目の洗顔として週2回から使用し、慣れれば毎日も可能です。量は鼻のみなら小指の先、全顔なら中指の先程度。3～5分、Tゾーンはしっかり、フェイスラインは軽くマッサージします。'
    },
    {
      id: 'balancer-toner', label: 'バランサートナー',
      terms: ['バランサートナー', 'バランサー トナー', 'ゼオのトナー', 'ゼオトナー', '化粧水'],
      answer: '次に使う美容液の浸透を助けるため、肌のpHを弱酸性へ整える化粧水です。コットンは使わず、手のひらへ2振りして塗布します。直後の軽い刺激感は起こり得ますが、一日中続く刺激や強い皮膚炎症状がある場合は使用を中止して受診してください。'
    },
    {
      id: 'daily-pd', label: 'デイリーPD',
      terms: ['デイリーPD', 'デイリーpd', 'デイリーＰＤ', 'デイリー ピーディー'],
      answer: '紫外線ダメージ対策と抗酸化・バリアケアを目的とした乳液です。1回1プッシュを朝晩、または朝にデイリーPD・夜にRCクリームを使用します。守りのレチノールを含みますが、院内パンフレットでは妊娠中使用可・休薬不要・皮むけなしと案内しています。'
    },
    {
      id: 'rc-cream', label: 'RCクリーム',
      terms: ['RCクリーム', 'rcクリーム', 'RC クリーム', 'ゼオの保湿クリーム'],
      answer: '保湿・バリアケアに加え、ハリや小じわを支える成分を含む夜用クリームです。夜に1回1プッシュ使用し、標準的には朝にデイリーPD・夜にRCクリームと使い分けます。短期集中プログラム中など個別の指示がある場合は、その指示を優先してください。'
    },
    {
      id: 'miramin', label: 'ミラミン',
      terms: ['ミラミン', 'MELAMIN', 'melamin'],
      answer: 'ハイドロキノンを配合し、シミ・肝斑・くすみなどの色調を整える製品です。標準的にはトナーの後に使用しますが、塗る範囲・量・朝夜の使用は治療計画で調整します。かゆみ、腫れ、水疱、滲出液、激しい痛みがある場合は中止して受診してください。'
    },
    {
      id: 'miramix', label: 'ミラミックス',
      terms: ['ミラミックス', 'ミラミクス', 'MELAMIX', 'melamix'],
      answer: 'ハイドロキノン配合の製品で、処方されたトレチノインと混ぜて使用します。標準的には、ミラミックスとトレチノイン以外の製品を2週間使用して肌を整えた後に開始します。混合比・使用量・塗布範囲は処方時の指示を優先してください。'
    },
    {
      id: 'brightalive', label: 'ブライタライブ',
      terms: ['ブライタライブ', 'ブライトアライブ', 'BRIGHTALIVE', 'brightalive'],
      answer: 'ハイドロキノンを含まず、シミ・くすみ・色むらを整えるマイルドなブライトニング美容液です。1回1プッシュを朝晩、ほかの美容液より前に使用します。ナッツアレルギーがある方は使用できません。'
    },
    {
      id: 'c-serum', label: 'シーセラム',
      terms: ['シーセラム', 'Cセラム', 'C-セラム', 'C SERUM', 'ゼオのビタミンC'],
      answer: 'パウダー状ビタミンCによる抗酸化・紫外線ダメージケアと透明感を目的とした美容液です。1回1～2プッシュを朝晩、ほかの美容液より前に使用します。使い始めの刺激感は徐々に慣れることがあります。'
    },
    {
      id: 'skin-bright-serum', label: 'スキンブライセラム',
      terms: ['スキンブライセラム', 'スキンブライ セラム', 'スキンブライセラム0.25', 'スキンブライセラム0.5', 'スキンブライセラム1.0'],
      answer: 'レチノールを含み、ターンオーバーを支えてくすみがたまりにくい肌を目指す製品です。ブライタライブの後、夜に1回1～2プッシュ、週3回から開始します。濃度と肌状態に応じて調整し、夏は冷蔵庫で保管してください。'
    },
    {
      id: 'w-texture-repair', label: 'Wテクスチャーリペア',
      terms: ['Wテクスチャーリペア', 'Wテクスチャー リペア', 'ダブルテクスチャーリペア', 'wテクスチャー'],
      answer: 'レチノールにより、くすみ・キメ・ハリを整える夜用製品です。ブライタライブの後、夜に1プッシュを2～3日に1回使用します。皮むけを感じることがありますので、反応に応じて頻度を調整してください。'
    },
    {
      id: 'ar-night-repair', label: 'ARナイトリペア',
      terms: ['ARナイトリペア', 'AR ナイトリペア', 'arナイトリペア', 'ナイトリペア'],
      answer: '高濃度レチノールによる、くすみ・たるみなどの長期エイジングケア製品です。週1～2日、夜に化粧水の後へ1プッシュ使用します。赤みや皮むけが起こる可能性があり、目周り・口周りでは反応が強く出やすいため注意してください。'
    },
    {
      id: 'g-factor-serum', label: 'Gファクターセラム',
      terms: ['Gファクターセラム', 'Gファクター セラム', 'gファクター', 'ジーファクターセラム'],
      answer: '成長因子などにより、弾力・なめらかさ・しなやかさを支える「塗る肌育」として案内している美容液です。夜、トナーの後に1プッシュ使用します。'
    },
    {
      id: 'firming-serum', label: 'ファーミングセラム',
      terms: ['ファーミングセラム', 'ファーミング セラム', 'FIRMING SERUM', 'firming serum'],
      answer: 'コラーゲン生成を支え、ハリやたるみ感の予防・ケアを目的とする美容液です。1回1プッシュを朝晩使用し、カプセル化されたビタミンA・Eの粒を塗りながらつぶしてなじませます。リフトアップ施術そのものではありません。'
    },
    {
      id: 'illumination-aox', label: 'イルミネーションAOXセラム',
      terms: ['イルミネーションAOXセラム', 'イルミネーション AOXセラム', 'AOXセラム', 'aoxセラム'],
      answer: '紫外線・近赤外線などによるダメージへの抗酸化ケアと、明るい肌印象を目指す乳液状美容液です。1回1プッシュを朝晩、または朝にAOX・夜にRCクリームを使用します。デイリーPDよりわずかに光沢感と粘度があります。'
    },
    {
      id: 'pfr', label: 'PFRコンセントレート',
      terms: ['PFRコンセントレート', 'PFR コンセントレート', 'pfr', 'PFR'],
      answer: '表情じわや小じわ、フェイスライン、ハリを支える複数のペプチドを配合した美容液です。院内パンフレットに使用量・頻度の明記がないため、購入時または診察時に案内された使用法を優先してください。'
    },
    {
      id: 'rosatrol', label: 'ロザトロール',
      terms: ['ロザトロール', 'ロザトロ―ル', 'ROSATROL', 'rosatrol', '赤ら顔のゼオ', '酒さのゼオ'],
      answer: '赤みやほてり、敏感な肌のバリアを支える美容液です。化粧水の後、朝晩1プッシュを赤みが気になる部位へ使用します。酒さを完全に治す製品ではなく、症状の緩和と管理を目的として案内しています。'
    },
    {
      id: 'neck-complex', label: 'ネックコンプレックス',
      terms: ['ネックコンプレックス', 'ネック コンプレックス', 'NECK COMPLEX', '首用ゼオ', '首のゼオ'],
      answer: '首・胸・目尻など皮膚が薄い部位の色むらとハリを支えるオールインワン製品です。夜に1回1プッシュ使用します。個別に塗布部位や頻度を案内されている場合は、その指示を優先してください。'
    },
    {
      id: 'stimulation-peel', label: 'スティミュレーションピール',
      terms: ['スティミュレーションピール', 'スティミレーションピール', '刺激ピール', 'ゼオの3日間'],
      answer: '高濃度レチノールを3～5日使用する短期集中ケアで、赤み・皮むけと約10日のダウンタイムを伴います。院内パンフレットでは朝夜、化粧水後に5～8プッシュとありますが、自己判断で開始・再開せず、必ず診察時の指示に従ってください。回復期はRCクリームで保護します。'
    },
    {
      id: 'body-emulsion', label: 'ボディエマルジョン', strictTerms: true,
      terms: ['ボディエマルジョン', 'ボディ エマルジョン', 'ゼオのボディ', '体のくすみゼオ'],
      answer: 'ボディエマルジョンは標準的にはボディー用です。ボディのざらつき・黒ずみ・くすみを整える乳液です。朝または夜の1日1回、適量を気になる部位へ塗布します。お風呂上がり5分以内の使用をおすすめしています。院内パンフレットでは妊娠中使用可・休薬不要・皮むけなしと案内しています。'
    },
    {
      id: 'sunscreen-primer', label: 'サンスクリーンプラスプライマー',
      terms: ['サンスクリーンプラスプライマー', 'サンスクリーン プラスプライマー', 'ゼオのプライマー', 'プライマーSPF30'],
      answer: '化粧下地を兼ねた日焼け止めです。朝のスキンケアの最後に十分量を均一に塗り、汗・摩擦・時間経過に応じて塗り直してください。'
    },
    {
      id: 'bs-sunscreen', label: 'BSサンスクリーン',
      terms: ['BSサンスクリーン', 'BS サンスクリーン', 'bsサンスクリーン', 'BS日焼け止め'],
      answer: '紫外線から肌を守る日焼け止めです。朝のスキンケアの最後に十分量を均一に塗り、汗・摩擦・時間経過に応じて塗り直してください。'
    }
  ];

  intents.push(...zeoProducts.map(product => ({
    id: `zeo-product-${product.id}`,
    label: product.label,
    terms: product.terms,
    searches: [product.label, 'ゼオスキンヘルス'],
    answer: product.answer
  })));


  const treatmentIntents = [
    { id:'treatment-spots', kind:'treatment', label:'シミ取り', terms:['シミ','しみ','shimi','シミ取り','しみとり','しみ取り','シミとり','シミレーザー','しみレーザー','シミ取りレーザー','しみ取りレーザー','Qスイッチルビーレーザー','qスイッチ','ルビーレーザー','老人性色素斑','日光黒子'], searches:['シミ取り','Qスイッチルビーレーザー','シミレーザー'] },
    { id:'treatment-mole', kind:'treatment', label:'ほくろ取り', terms:['ほくろ','ホクロ','黒子','ほくろ取り','ホクロ取り','mole','炭酸ガスレーザー'], searches:['ほくろ取り','炭酸ガスレーザー'] },
    { id:'treatment-melasma', kind:'treatment', label:'肝斑', terms:['肝斑','かんぱん','カンパン','kanpan','melasma'], searches:['肝斑'] },
    { id:'treatment-acne', kind:'treatment', label:'ニキビ治療', terms:['ニキビ','にきび','nikibi','acne','尋常性ざ瘡','尋常性痤瘡'], searches:['ニキビ治療','ニキビ'] },
    { id:'treatment-acne-scar', kind:'treatment', label:'ニキビ跡', terms:['ニキビ跡','にきび跡','ニキビあと','にきびあと','acne scar','痤瘡瘢痕','クレーター'], searches:['ニキビ跡','CO2フラクショナルレーザー'] },
    { id:'treatment-rejuran', kind:'treatment', label:'リジュランヒーラー', terms:['リジュラン','りじゅらん','リジュラン注射','リジュランヒーラー','リジュラン ヒーラー','rejuran','rejuran healer','サーモン注射','さーもん注射','PN注射','ポリヌクレオチド','polynucleotide'], searches:['リジュラン','リジュランヒーラー'] },
    { id:'treatment-skinbooster', kind:'treatment', label:'肌育注射', terms:['肌育','肌育注射','肌育治療','はだいく','hadaiku','スキンブースター','skin booster','水光注射','スネコス','sunekos','ベビーコラーゲン','フィルロード','fillroad','美肌注射'], searches:['肌育注射','スキンブースター比較'] },
    { id:'treatment-tattoo-removal', kind:'treatment', label:'タトゥー・刺青・入れ墨除去', terms:['タトゥー','たとぅー','tattoo','tattoos','タトゥー除去','タトゥー消したい','タトゥーを消したい','刺青','しせい','いれずみ','イレズミ','刺青除去','刺青を消したい','入れ墨','入墨','入れ墨除去','入れ墨を消したい','和彫り','わぼり','和彫り除去','ワンポイントタトゥー','カラータトゥー','黒いタトゥー','ピコレーザーでタトゥー除去'], searches:['タトゥー除去','刺青除去','入れ墨除去'] },
    { id:'treatment-artmake-removal', kind:'treatment', label:'アートメイク除去', terms:['アートメイク','アートメーク','あーとめいく','artmake','art make','permanent makeup','アートメイク除去','アートメイク消去','アートメイクを消したい','アートメイクを薄くしたい','眉アート','眉アートメイク','眉毛アートメイク','眉アートメイク除去','眉アート除去','眉タトゥー','眉タトゥー除去','アイブロウタトゥー','アートメイク修正','アートメイクが濃い','アートメイクが濃すぎる','赤くなったアートメイク','オレンジになったアートメイク','アイラインアートメイク除去'], searches:['アートメイク除去','眉アートメイク除去'] },
    { id:'treatment-botox', kind:'treatment', label:'ボトックス', terms:['ボトックス','ぼとっくす','botox','ボツリヌストキシン','ボツリヌス注射'], searches:['ボトックス'] },
    { id:'treatment-hyaluronic', kind:'treatment', label:'ヒアルロン酸', terms:['ヒアルロン酸','ひあるろん酸','ひあるろんさん','ヒアルロン酸注射','hyaluronic acid','フィラー'], searches:['ヒアルロン酸'] },
    { id:'treatment-hifu', kind:'treatment', label:'HIFU', terms:['HIFU','hifu','ハイフ','はいふ','ウルトラセルZi','ウルトラセルジー'], searches:['HIFU','ハイフ'] },
    { id:'treatment-hair-removal', kind:'treatment', label:'医療脱毛', terms:['脱毛','医療脱毛','だつもう','datsumou','レーザー脱毛','ニードル脱毛'], searches:['医療脱毛','脱毛'] },
    { id:'treatment-zoskin', kind:'treatment', label:'ゼオスキン', terms:['ゼオスキン','ぜおすきん','ゼオ','ぜお','zo','zoskin','zo skin','ゼオスキンヘルス','ぜおすきんへるす'], searches:['ゼオスキンヘルス'] },
    { id:'treatment-co2', kind:'treatment', label:'CO2フラクショナルレーザー', terms:['CO2フラクショナル','co2フラクショナル','フラクショナルレーザー','炭酸ガスフラクショナル'], searches:['CO2フラクショナルレーザー'] },
    { id:'treatment-dye', kind:'treatment', label:'色素レーザー', terms:['色素レーザー','しきそレーザー','ダイレーザー','dye laser','Vビーム','赤いニキビ跡'], searches:['色素レーザー','赤いニキビ跡'] },
    { id:'treatment-fatx', kind:'treatment', label:'脂肪溶解注射', terms:['脂肪溶解注射','しぼうようかい注射','脂肪溶解','fat x core','fatxcore','ファットエックスコア'], searches:['脂肪溶解注射','FAT X CORE'] },
    { id:'treatment-isotretinoin', kind:'treatment', label:'イソトレチノイン', terms:['イソトレチノイン','いそとれちのいん','isotretinoin','イソトレ','ロアキュタン','アキュテイン'], searches:['イソトレチノイン'] },
    { id:'treatment-pinkglow', kind:'treatment', label:'Pink Glow', terms:['Pink Glow','pinkglow','ピンクグロー','ぴんくぐろー','美白肌育注射'], searches:['Pink Glow','ピンクグロー'] },
    { id:'treatment-juvelook', kind:'treatment', label:'ジュベルックボリューム', terms:['ジュベルックボリューム','じゅべるっくぼりゅーむ','juvelook volume','ジュベルック'], searches:['ジュベルックボリューム'] },
    { id:'treatment-re2o', kind:'treatment', label:'リトゥオ・ジュブアセル', terms:['リトゥオ','りとぅお','re2o','ジュブアセル','じゅぶあせる','juveacell','ECM製剤'], searches:['リトゥオ','ジュブアセル'] },
    { id:'treatment-pore', kind:'treatment', label:'毛穴治療', terms:['毛穴','けあな','keana','毛穴治療','毛穴開き','たるみ毛穴','黒ずみ毛穴'], searches:['毛穴治療','毛穴'] },
    { id:'treatment-wrinkles', kind:'treatment', label:'しわ治療', terms:['しわ','シワ','皺','しわ治療','シワ治療','wrinkle','wrinkles','小じわ','小ジワ','こじわ','コジワ','小皺','ちいさなしわ','小さなしわ','小さなシワ','小さいしわ','小さいシワ','細かいしわ','細かいシワ','細いしわ','細いシワ','微細じわ','微細なシワ','乾燥じわ','乾燥ジワ','乾燥小じわ','ちりめんじわ','ちりめんジワ','ちりめん皺','縮緬じわ','目元の細かい線','fine line','fine lines'], searches:['小じわ','ちりめんじわ','しわ治療'] }
  ];


  const treatmentGuideMap = {
    'treatment-spots': { url:'/service/q-switch-ruby-laser/', targets:{ pain:'text:シミ取りレーザーは痛いですか？', downtime:'#downtime', risk:'#risks', price:'#price', effect:'text:シミ取りレーザーとは', duration:'#downtime' } },
    'treatment-mole': { url:'/service/hokuro/', targets:{ pain:'#main_contents', downtime:'#6', risk:'#8', price:'text:料金', duration:'#6' } },
    'treatment-melasma': { url:'/melasma/', targets:{} },
    'treatment-acne': { url:'/acne-treatment/', targets:{} },
    'treatment-acne-scar': { url:'/acne-treatment/', targets:{} },
    'treatment-rejuran': { url:'/service/rejuran/', defaultGuide:'サケ由来のPN（ポリヌクレオチド）で、ちりめんじわ・たるみ毛穴の原因となる真皮のコラーゲンを育てる肌育注射です。1回2cc 62,500円（税込・薬剤代）、モニター価格あり。', targets:{ pain:'#flow', downtime:'#downtime', risk:'#downtime', price:'#price', effect:'#mechanism', duration:'#schedule', frequency:'#schedule' } },
    'treatment-skinbooster': { url:'/service/skin-booster-comparison/', targets:{ pain:'text:痛みとダウンタイム', downtime:'text:痛みとダウンタイム', risk:'text:主な副作用・注意点', price:'text:総額と追加費用', duration:'text:必要回数と持続', frequency:'text:必要回数と持続' } },
    'treatment-tattoo-removal': { url:'/service/tattoo-removal/', defaultGuide:'タトゥー・刺青・入れ墨をピコレーザーで薄くする治療です。黒・カラーとも面積で料金が決まり、日曜日限定で診療します。', targets:{ pain:'#tt-risk', downtime:'#tt-after', risk:'#tt-risk', price:'#tt-price', effect:'#tt-count', duration:'#tt-count', frequency:'#tt-count' } },
    'treatment-artmake-removal': { url:'/service/artmake-removal/', defaultGuide:'眉などのアートメイクをピコレーザーで薄くする治療です。色素の変色リスクを確認しながら行い、日曜日限定で診療します。', targets:{ pain:'#tt-risk', downtime:'#tt-after', risk:'#tt-risk', price:'#tt-price', effect:'#tt-count', duration:'#tt-count', frequency:'#tt-count' } },
    'treatment-botox': { url:'/service/botox/', targets:{ pain:'text:ダウンタイム・副作用', downtime:'text:ダウンタイム・副作用', risk:'text:ダウンタイム・副作用', price:'#bx-price', effect:'text:効果が出るまでと施術間隔', duration:'text:効果が出るまでと施術間隔', frequency:'text:効果が出るまでと施術間隔' } },
    'treatment-hyaluronic': { url:'/service/hyaluronic-acid/', targets:{ pain:'#ha-downtime', downtime:'#ha-downtime', risk:'#ha-risk', price:'#ha-price' } },
    'treatment-hifu': { url:'/service/hifu/', targets:{ pain:'text:痛みはありますか？', downtime:'text:ダウンタイム・副作用', risk:'text:ダウンタイム・副作用', price:'#price', effect:'text:期待できる効果', duration:'text:効果の目安と持続は？', frequency:'text:どのくらいの頻度が良いですか？' } },
    'treatment-hair-removal': { url:'/service/datsumou/', defaultGuide:'医療脱毛の治療内容・料金・注意事項をご案内します。', targets:{ downtime:'text:ダウンタイムとアフターケア', risk:'#hr-risk', price:'#hr-price', effect:'#hr-cycle', duration:'#hr-cycle', frequency:'#hr-cycle' } },
    'treatment-zoskin': { url:'/service/zoskinhealth/', defaultGuide:'ゼオスキンヘルスの製品・使用方法・治療プログラムをご案内します。', targets:{ price:'text:料金（税込）' } },
    'treatment-co2': { url:'/service/co2laser/', targets:{ pain:'#co2-downtime', downtime:'#co2-downtime', risk:'text:治療に伴う主なリスク・副作用', price:'#co2-price', effect:'#co2-downtime', duration:'#co2-count', frequency:'#co2-count' } },
    'treatment-dye': { url:'/service/dye-laser/', targets:{ risk:'#dye-safety', price:'#dye-price' } },
    'treatment-fatx': { url:'/service/fat-x-core/', targets:{ pain:'#6', downtime:'#6', risk:'#6', effect:'#3', duration:'#3', frequency:'#3' } },
    'treatment-isotretinoin': { url:'/service/isotretinoin/', targets:{ pain:'#主な副作用', downtime:'#主な副作用', risk:'#主な副作用', price:'#料金税込', effect:'#イソトレチノインの効果はいつから現れる', duration:'#研究データから見る効果と再発' } },
    'treatment-pinkglow': { url:'/service/pinkglow/', targets:{ pain:'text:ダウンタイムは？', downtime:'text:ダウンタイムは？', risk:'text:リスク・副作用・施術を受けられない方', price:'#pg-price', effect:'text:効果はどのくらいで出るの？', duration:'text:効果はどのくらいで出るの？', frequency:'text:どのくらいの頻度で行う？' } },
    'treatment-juvelook': { url:'/service/juvelookvolume/', targets:{ pain:'#sec11', downtime:'#sec11', risk:'#sec11', price:'#sec9', effect:'#sec4', duration:'#sec7', frequency:'#sec7' } },
    'treatment-re2o': { url:'/service/re2o-juveacell/', targets:{ pain:'#rj-downtime', downtime:'#rj-downtime', risk:'#rj-risk-title', price:'#rj-price', duration:'#rj-treatment', frequency:'#rj-treatment' } },
    'treatment-pore': { url:'/pore/', targets:{} },
    'treatment-wrinkles': { url:'/wrinkles/', targets:{}, defaultGuide:true }
  };

  const questionAspects = [
    { id:'pain', label:'痛み・麻酔', terms:['痛み','痛い','いたい','疼痛','麻酔'], description:'痛みや麻酔についての説明へ移動します。' },
    { id:'downtime', label:'ダウンタイム', terms:['ダウンタイム','腫れ','はれ','赤み','内出血','皮むけ','皮剥け','かさぶた','テープ'], description:'ダウンタイムと施術後の経過についての説明へ移動します。' },
    { id:'risk', label:'リスク・副作用', terms:['リスク','副作用','危険','危険性','合併症','注意点','デメリット'], description:'主なリスク・副作用についての説明へ移動します。' },
    { id:'price', label:'料金', terms:['料金','価格','値段','費用','いくら','金額'], description:'料金の説明へ移動します。' },
    { id:'duration', label:'効果の持続期間', terms:['いつまで持つ','いつまでもつ','どれくらい持つ','どのくらい持つ','何ヶ月持つ','何か月持つ','持続','効果期間','効果はいつまで','もちは','持ちは'], description:'効果の持続期間についての説明へ移動します。' },
    { id:'frequency', label:'頻度・施術間隔・回数', terms:['頻度','間隔','何回','回数','ペース','何ヶ月おき','何か月おき','何週間おき','どのくらいの頻度'], description:'推奨される頻度・間隔・回数についての説明へ移動します。' },
    { id:'effect', label:'効果', terms:['効果','効く','きく','効き目','いつ効く','いつから効く','いつから効果','何に効く'], description:'期待できる効果についての説明へ移動します。' }
  ];

  const findQuestionAspect = query => {
    const normalizedQuery = normalize(query);
    return questionAspects.find(aspect => aspect.terms.some(term => normalizedQuery.includes(normalize(term)))) || null;
  };

  const guideUrl = (path, target) => {
    const base = new URL(path, location.origin).href.replace(/#.*$/, '');
    if (!target) return base;
    if (target.startsWith('#')) return base + target;
    const text = target.replace(/^text:/, '');
    return base + '#:~:text=' + encodeURIComponent(text);
  };

  const buildQuestionGuide = (query, matchedIntents) => {
    const treatment = matchedIntents.find(intent => intent.kind === 'treatment');
    const aspect = findQuestionAspect(query);
    if (!treatment) return null;
    const config = treatmentGuideMap[treatment.id];
    if (!config) return null;
    if (!aspect) {
      if (!config.defaultGuide) return null;
      return {
        url: guideUrl(config.url, ''),
        title: treatment.label,
        description: typeof config.defaultGuide === 'string' ? config.defaultGuide : '小じわ・ちりめんじわを含む、しわ治療の総合案内です。',
        directGuide: true
      };
    }
    return {
      url: guideUrl(config.url, config.targets[aspect.id] || ''),
      title: treatment.label + '：' + aspect.label,
      description: aspect.description,
      directGuide: true
    };
  };


  const buildResultQuestionGuide = (query, rankedItems) => {
    const aspect = findQuestionAspect(query);
    const item = rankedItems[0];
    if (!aspect || !item) return null;
    const fallbackTargets = {
      pain: 'text:痛み',
      downtime: 'text:ダウンタイム',
      risk: 'text:リスク',
      price: 'text:料金',
      duration: 'text:持続',
      frequency: 'text:頻度',
      effect: 'text:効果'
    };
    return {
      url: guideUrl(item.url, fallbackTargets[aspect.id] || ''),
      title: item.title + '：' + aspect.label,
      description: aspect.description,
      directGuide: true
    };
  };

  const prioritizeQuestionGuide = (items, guide) => {
    if (!guide) return items;
    const guideBase = guide.url.split('#')[0].replace(/\/$/, '');
    const rest = items.filter(item => item.url.split('#')[0].replace(/\/$/, '') !== guideBase);
    return [guide, ...rest].slice(0, RESULT_LIMIT);
  };

  const findIntents = query => {
    const normalizedQuery = normalize(query);
    return [...intents, ...treatmentIntents].map(intent => {
      let score = 0;
      intent.terms.forEach(term => {
        const normalizedTerm = normalize(term);
        if (!normalizedTerm) return;
        if (normalizedQuery === normalizedTerm) score = Math.max(score, 100);
        else if (normalizedQuery.includes(normalizedTerm)) score = Math.max(score, 82);
        else if (!intent.strictTerms && normalizedTerm.includes(normalizedQuery)) score = Math.max(score, 82);
        else if (!intent.strictTerms) score = Math.max(score, Math.round(diceSimilarity(normalizedQuery, normalizedTerm) * 70));
      });
      return { ...intent, score };
    }).filter(intent => intent.score >= 38).sort((a, b) => b.score - a.score);
  };
  const searchSvg = `
    <span class="sg-brand-mark" aria-hidden="true">
      <span class="sg-brand-i"></span>
      <span class="sg-brand-lens"></span>
      <span class="sg-brand-ring"></span>
    </span>`;
  const arrowSvg = `<svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h12M11 6l4 4-4 4"></path></svg>`;
  const closeSvg = `<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 5l14 14M19 5 5 19"></path></svg>`;

  const style = document.createElement('style');
  style.id = STYLE_ID;
  style.textContent = `
    #${ROOT_ID}{--bg:#f7f5f0;--paper:#fcfbf8;--ink:#273238;--blue:#a88860;--deep:#5a4637;--pale:#e8eff1;--line:#dce3e2;--gold:#a38b63;--gold-light:#d8c39e;position:fixed;right:22px;bottom:22px;z-index:2147483000;color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Hiragino Kaku Gothic ProN","Yu Gothic",YuGothic,"Noto Sans JP",sans-serif;letter-spacing:.035em}
    #${ROOT_ID},#${ROOT_ID} *{box-sizing:border-box}
    #${ROOT_ID} button,#${ROOT_ID} input{font:inherit}
    #${ROOT_ID} svg{display:block;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:square;stroke-linejoin:miter}
    #${ROOT_ID} .sg-brand-mark{position:relative;display:block;width:42px;height:48px;overflow:visible}
    #${ROOT_ID} .sg-brand-i{position:absolute;inset:1px 7px 1px 7px;background-image:url("https://ishidahihuka.jp/wp-content/uploads/2023/04/logo375.png");background-repeat:no-repeat;background-size:auto 46px;background-position:-7px center}
    #${ROOT_ID} .sg-brand-lens{position:absolute;left:5px;top:13px;width:27px;height:27px;overflow:hidden;border-radius:50%;background-image:url("https://ishidahihuka.jp/wp-content/uploads/2023/04/logo375.png");background-repeat:no-repeat;background-size:auto 74px;background-position:-11px -23px;box-shadow:0 0 0 2px rgba(253,251,242,.9) inset}
    #${ROOT_ID} .sg-brand-ring{position:absolute;left:4px;top:12px;width:29px;height:29px;border:2px solid #6b513b;border-radius:50%;box-shadow:0 0 0 1px #d8c39e,0 2px 4px rgba(69,62,63,.2)}
    #${ROOT_ID} .sg-brand-ring::after{content:"";position:absolute;width:15px;height:4px;right:-11px;bottom:-6px;background:linear-gradient(90deg,#8f6c48,#453e3f);border:1px solid #d8c39e;transform:rotate(45deg);transform-origin:left center}
    #${ROOT_ID} .sg-launcher{position:relative;display:grid;grid-template-columns:52px auto;align-items:stretch;min-width:224px;min-height:58px;margin-left:auto;padding:0;overflow:hidden;border:1px solid rgba(163,139,99,.95);border-radius:2px;color:#fff;background:radial-gradient(circle at 83% 28%,rgba(180,112,124,.55) 0 2px,transparent 3px),radial-gradient(circle at 68% 72%,rgba(116,152,180,.5) 0 2px,transparent 3px),linear-gradient(90deg,#a88860 0%,#b09470 22%,#d0c0a8 50%,#b09470 78%,#a88860 100%);box-shadow:0 15px 36px rgba(39,50,56,.25),0 0 0 1px rgba(255,255,255,.25) inset;cursor:pointer}
    #${ROOT_ID} .sg-launcher::before{content:"";position:absolute;top:0;left:52px;right:0;height:2px;background:linear-gradient(90deg,transparent,var(--gold-light),#f0dfbd,var(--gold-light),transparent)}
    #${ROOT_ID} .sg-launcher::after{content:"";position:absolute;inset:0;background:linear-gradient(105deg,transparent 15%,rgba(255,255,255,.08) 43%,transparent 70%);pointer-events:none}
    #${ROOT_ID} .sg-launcher-icon{position:relative;z-index:1;display:grid;place-items:center;color:#5a4637;background:linear-gradient(145deg,#fffefb 0%,#eee6d7 100%);border-right:1px solid #a88860}
    #${ROOT_ID} .sg-launcher-icon .sg-brand-mark{transform:scale(.82)}
    #${ROOT_ID} .sg-launcher-copy{position:relative;z-index:1;display:grid;align-content:center;gap:3px;padding:8px 17px;text-align:left;white-space:nowrap}
    #${ROOT_ID} .sg-launcher-title{font-size:14px;font-weight:700;letter-spacing:.08em}
    #${ROOT_ID} .sg-launcher-sub{font-size:9px;font-weight:500;opacity:.82}
    #${ROOT_ID} .sg-panel{display:none;width:min(430px,calc(100vw - 28px));max-height:min(690px,calc(100vh - 108px));margin-bottom:10px;overflow:hidden;border:1px solid var(--gold);border-top:3px solid var(--gold);border-radius:2px;background:var(--paper);box-shadow:0 22px 60px rgba(39,50,56,.25)}
    #${ROOT_ID}.is-open .sg-panel{display:flex;flex-direction:column}
    #${ROOT_ID}.is-open .sg-launcher-copy{display:none}
    #${ROOT_ID}.is-open .sg-launcher{min-width:54px;grid-template-columns:52px}
    #${ROOT_ID}.is-open .sg-launcher::before{left:0}
    #${ROOT_ID}.is-open .sg-launcher-icon{border-right:0}
    #${ROOT_ID} .sg-head{position:relative;display:grid;grid-template-columns:36px minmax(0,1fr) 34px;gap:11px;align-items:center;padding:16px;color:#fff;background:radial-gradient(circle at 88% 30%,rgba(180,112,124,.52) 0 3px,transparent 4px),radial-gradient(circle at 73% 72%,rgba(116,152,180,.48) 0 3px,transparent 4px),linear-gradient(90deg,#a88860 0%,#b09470 24%,#d0c0a8 52%,#b09470 78%,#a88860 100%)}
    #${ROOT_ID} .sg-head::after{content:"";position:absolute;left:62px;right:50px;bottom:0;height:1px;background:linear-gradient(90deg,transparent,var(--gold-light),transparent)}
    #${ROOT_ID} .sg-head-mark{display:grid;place-items:center;width:36px;height:36px;color:#5a4637;background:linear-gradient(145deg,#fffefb,#eee6d7);border:1px solid #a88860}
    #${ROOT_ID} .sg-head-mark .sg-brand-mark{transform:scale(.68)}
    #${ROOT_ID} .sg-head-title{display:block;font-size:clamp(14px,3.8vw,16px);font-weight:700;line-height:1.35;white-space:nowrap}
    #${ROOT_ID} .sg-head-note{display:block;margin-top:3px;font-size:9px;opacity:.82;white-space:nowrap}
    #${ROOT_ID} .sg-close{display:grid;place-items:center;width:34px;height:34px;padding:0;border:0;color:#fff;background:transparent;cursor:pointer}
    #${ROOT_ID} .sg-close svg{width:21px;height:21px}
    #${ROOT_ID} .sg-body{overflow-y:auto;padding:17px;overscroll-behavior:contain;background:linear-gradient(180deg,#fcfbf8 0%,#f7f5f0 100%)}
    #${ROOT_ID} .sg-lead{margin:0 0 13px;color:#5d6a70;font-size:12px;line-height:1.8}
    #${ROOT_ID} .sg-form{display:grid;grid-template-columns:minmax(0,1fr) 78px;border:1px solid var(--blue);background:#fff;box-shadow:0 0 0 3px rgba(163,139,99,.1)}
    #${ROOT_ID} .sg-input{min-width:0;height:50px;padding:0 14px;border:0;outline:0;color:var(--ink);background:#fff;font-size:14px}
    #${ROOT_ID} .sg-input::placeholder{color:#8a969a}
    #${ROOT_ID} .sg-submit{height:50px;padding:0 10px;border:0;border-left:1px solid var(--gold);color:#fff;background:linear-gradient(135deg,#b09470,#6b513b);font-size:12px;font-weight:700;cursor:pointer}
    #${ROOT_ID} .sg-submit:disabled{opacity:.58;cursor:wait}
    #${ROOT_ID} .sg-quick{display:flex;flex-wrap:wrap;gap:6px;margin-top:11px}
    #${ROOT_ID} .sg-quick button{padding:6px 9px;border:1px solid #d6c9af;border-radius:1px;color:var(--deep);background:linear-gradient(180deg,#fffdf8,#eee8dc);font-size:10px;line-height:1.3;cursor:pointer}
    #${ROOT_ID} .sg-status{min-height:18px;margin:14px 0 0;color:#65757b;font-size:11px;line-height:1.6}
    #${ROOT_ID} .sg-status[hidden]{display:none}
    #${ROOT_ID} .sg-answer{margin-top:9px;padding:14px;border:1px solid #d5c5a8;border-left:4px solid var(--gold);background:linear-gradient(135deg,#fffdf8,#f2ede3)}
    #${ROOT_ID} .sg-answer-urgent{border-color:#b75b55;border-left-color:#9f332c;background:linear-gradient(135deg,#fff8f7,#f7e7e5)}
    #${ROOT_ID} .sg-answer-label{display:block;margin-bottom:7px;color:var(--gold);font-size:9px;font-weight:700;letter-spacing:.12em}
    #${ROOT_ID} .sg-answer-title{display:block;margin-bottom:8px;color:var(--deep);font-size:13px;font-weight:700;line-height:1.55}
    #${ROOT_ID} .sg-answer-text{margin:0;color:#3d4a50;font-size:11px;line-height:1.85}
    #${ROOT_ID} .sg-results{display:grid;gap:8px;margin-top:9px}
    #${ROOT_ID} .sg-result{display:grid;grid-template-columns:minmax(0,1fr) 24px;gap:10px;align-items:center;padding:12px;border:1px solid var(--line);border-left:3px solid var(--blue);color:var(--ink);background:#fff;text-decoration:none;transition:border-color .18s ease,background .18s ease,transform .18s ease}
    #${ROOT_ID} .sg-result:hover{border-color:var(--gold);background:#fffdf8;transform:translateX(2px)}
    #${ROOT_ID} .sg-result-kind{display:block;margin-bottom:4px;color:var(--gold);font-size:9px;font-weight:700;letter-spacing:.12em}
    #${ROOT_ID} .sg-result-title{display:block;font-size:13px;font-weight:700;line-height:1.55}
    #${ROOT_ID} .sg-result-desc{display:-webkit-box;margin-top:4px;overflow:hidden;color:#6c787d;font-size:10px;line-height:1.55;-webkit-box-orient:vertical;-webkit-line-clamp:2}
    #${ROOT_ID} .sg-result-arrow{color:var(--blue)}
    #${ROOT_ID} .sg-result-arrow svg{width:20px;height:20px}
    #${ROOT_ID} .sg-empty{margin-top:9px;padding:12px;border:1px solid var(--line);background:var(--bg);font-size:11px;line-height:1.8}
    #${ROOT_ID} .sg-empty a{color:var(--deep);font-weight:700;text-decoration:underline}
    #${ROOT_ID} .sg-foot{margin:14px 0 0;padding-top:11px;border-top:1px solid var(--line);color:#7a868a;font-size:9px;line-height:1.65}

    /* v3.5 approved artwork: use the approved raster exactly, without regenerated stones or color dots */
    #${ROOT_ID} .sg-launcher{
      display:block;width:344px;min-width:344px;height:80px;min-height:80px;
      padding:0;border:0;border-radius:0;color:transparent;
      background-image:url("${APPROVED_BANNER}");background-size:344px 80px;background-position:left top;background-repeat:no-repeat;
      box-shadow:0 10px 28px rgba(69,62,63,.22)
    }
    #${ROOT_ID} .sg-launcher::before,#${ROOT_ID} .sg-launcher::after{display:none}
    #${ROOT_ID} .sg-launcher-icon,#${ROOT_ID} .sg-launcher-copy{opacity:0;pointer-events:none}
    #${ROOT_ID}.is-open .sg-launcher{
      display:block;width:80px;min-width:80px;height:80px;min-height:80px;
      background-image:url("${APPROVED_BANNER}");background-size:344px 80px;background-position:left top;background-repeat:no-repeat
    }
    #${ROOT_ID} .sg-head{
      min-height:80px;padding:0 12px 0 0;grid-template-columns:minmax(0,1fr) 38px;gap:0;
      background-image:url("${APPROVED_BANNER}");background-size:100% 100%;background-position:center;background-repeat:no-repeat
    }
    #${ROOT_ID} .sg-head::after{display:none}
    #${ROOT_ID} .sg-head-mark,#${ROOT_ID} .sg-head>span:nth-child(2){opacity:0;pointer-events:none}
    #${ROOT_ID} .sg-close{grid-column:2;width:34px;height:34px;color:#fff;background:rgba(69,62,63,.34);border:1px solid rgba(255,255,255,.45)}

    @media(max-width:767px){#${ROOT_ID}{right:0;bottom:0;width:50vw;height:50px}#${ROOT_ID} .sg-panel{position:absolute;right:0;bottom:50px;width:calc(100vw - 24px);max-height:calc(100dvh - 72px);margin:0 0 8px}#${ROOT_ID} .sg-launcher{width:100%;min-width:0;min-height:50px;height:50px;grid-template-columns:50px minmax(0,1fr);border-bottom:0}#${ROOT_ID}.is-open .sg-launcher{width:50px;min-width:50px;height:50px;grid-template-columns:50px;margin-left:auto}#${ROOT_ID} .sg-launcher::before{left:50px}#${ROOT_ID} .sg-launcher-copy{gap:1px;padding:5px 7px;white-space:normal}#${ROOT_ID} .sg-launcher-title{font-size:13px;line-height:1.2}#${ROOT_ID} .sg-launcher-sub{font-size:7px;line-height:1.25;letter-spacing:0}#${ROOT_ID} .sg-body{padding:14px}#${ROOT_ID} .sg-head{grid-template-columns:34px minmax(0,1fr) 30px;padding:14px 12px;gap:8px}#${ROOT_ID} .sg-head-note{font-size:8px}#${ROOT_ID} .sg-result-title{font-size:12px}}

    @media(max-width:767px){
      #${ROOT_ID} .sg-launcher{display:block;width:100%;min-width:0;height:50px;min-height:50px;background-size:100% 100%;background-position:left top}
      #${ROOT_ID}.is-open .sg-launcher{display:block;width:50px;min-width:50px;height:50px;min-height:50px;background-size:215px 50px;background-position:left top}
      #${ROOT_ID} .sg-head{min-height:70px;padding:0 10px 0 0;grid-template-columns:minmax(0,1fr) 34px;gap:0;background-size:100% 100%}
      #${ROOT_ID} .sg-close{grid-column:2}
    }


    /* v3.6 expanded header: approved artwork is an independent image; never stretch it */
    #${ROOT_ID} .sg-panel{width:min(392px,calc(100vw - 28px))}
    #${ROOT_ID} .sg-head{
      display:grid;grid-template-columns:minmax(0,344px) 48px;align-items:center;
      min-height:80px;height:auto;padding:0;gap:0;overflow:hidden;
          background:#b8aa92;background-image:none
    }
    #${ROOT_ID} .sg-head-art{
          display:block;width:344px;max-width:100%;height:auto;aspect-ratio:344/80;filter:saturate(.58) brightness(1.08) contrast(.94);
      object-fit:contain;object-position:left center;align-self:stretch
    }
    #${ROOT_ID} .sg-head-mark,#${ROOT_ID} .sg-head>span{display:none}
    #${ROOT_ID} .sg-close{
      position:relative;grid-column:2;justify-self:center;width:34px;height:34px;
      margin:0;padding:0;color:#fff;background:rgba(69,62,63,.34);
      border:1px solid rgba(255,255,255,.45)
    }
    @media(max-width:767px){
      #${ROOT_ID} .sg-panel{width:calc(100vw - 24px)}
            #${ROOT_ID} .sg-head{grid-template-columns:minmax(0,1fr) 42px;min-height:0;height:auto;padding:0;background:#b8aa92;background-image:none}
            #${ROOT_ID} .sg-head-art{width:100%;max-width:344px;height:auto;aspect-ratio:344/80;object-fit:contain;filter:saturate(.58) brightness(1.08) contrast(.94)}
      #${ROOT_ID} .sg-close{grid-column:2}
    }


    /* v3.7 approved Mincho artwork; preserve 344:74 ratio everywhere */
        #${ROOT_ID} .sg-launcher{width:344px;min-width:344px;height:74px;min-height:74px;background-image:url("${APPROVED_BANNER}");background-size:contain;background-position:center;background-repeat:no-repeat;background-color:#b8aa92;filter:saturate(.58) brightness(1.08) contrast(.94)}
    #${ROOT_ID}.is-open .sg-launcher{width:74px;min-width:74px;height:74px;min-height:74px;background-size:344px 74px;background-position:left top;background-repeat:no-repeat}
    #${ROOT_ID} .sg-head-art{width:344px;max-width:100%;height:auto;aspect-ratio:344/74;object-fit:contain;object-position:left center}
    @media(max-width:767px){
      #${ROOT_ID} .sg-launcher{width:100%;min-width:0;height:50px;min-height:50px;background-size:contain;background-position:center}
      #${ROOT_ID}.is-open .sg-launcher{width:50px;min-width:50px;height:50px;min-height:50px;background-size:232px 50px;background-position:left top}
      #${ROOT_ID} .sg-head-art{width:100%;max-width:344px;height:auto;aspect-ratio:344/74;object-fit:contain}
    }


    /* v3.8 exact natural dimensions: remove inherited stretch */
    #${ROOT_ID} .sg-panel{width:min(394px,calc(100vw - 28px))}
    #${ROOT_ID} .sg-head{grid-template-columns:344px 48px;min-height:74px;height:74px}
    #${ROOT_ID} .sg-head-art{display:block;width:344px;max-width:344px;height:74px;aspect-ratio:auto;align-self:center;object-fit:contain}
    @media(max-width:767px){
      #${ROOT_ID} .sg-panel{width:calc(100vw - 24px)}
      #${ROOT_ID} .sg-head{grid-template-columns:minmax(0,1fr) 42px;min-height:0;height:auto}
      #${ROOT_ID} .sg-head-art{width:100%;max-width:344px;height:auto;aspect-ratio:auto;align-self:center;object-fit:contain}
    }


    /* v3.9 complete frame, including both gold borders; preserve 344:78 */
    #${ROOT_ID} .sg-launcher{width:344px;min-width:344px;height:78px;min-height:78px;background-size:contain;background-position:center}
    #${ROOT_ID}.is-open .sg-launcher{width:78px;min-width:78px;height:78px;min-height:78px;background-size:344px 78px;background-position:left top}
    #${ROOT_ID} .sg-panel{width:min(394px,calc(100vw - 28px))}
    #${ROOT_ID} .sg-head{grid-template-columns:344px 48px;min-height:78px;height:78px}
    #${ROOT_ID} .sg-head-art{display:block;width:344px;max-width:344px;height:78px;aspect-ratio:auto;align-self:center;object-fit:contain;object-position:center}
    @media(max-width:767px){
      #${ROOT_ID} .sg-launcher{width:100%;min-width:0;height:50px;min-height:50px;background-size:contain;background-position:center}
      #${ROOT_ID}.is-open .sg-launcher{width:50px;min-width:50px;height:50px;min-height:50px;background-size:221px 50px;background-position:left top}
      #${ROOT_ID} .sg-head{grid-template-columns:minmax(0,1fr) 42px;min-height:0;height:auto}
      #${ROOT_ID} .sg-head-art{width:100%;max-width:344px;height:auto;aspect-ratio:auto;align-self:center;object-fit:contain}
    }

    @media(prefers-reduced-motion:reduce){#${ROOT_ID} .sg-result{transition:none}}
  `;

  const root = document.createElement('div');
  root.id = ROOT_ID;
  root.innerHTML = `
    <section class="sg-panel" role="dialog" aria-modal="false" aria-label="気になることを何でも検索" aria-hidden="true">
      <header class="sg-head">
        <img class="sg-head-art" src="${APPROVED_BANNER}" alt="" aria-hidden="true">
        <span class="sg-head-mark">${searchSvg}</span>
        <span><span class="sg-head-title">気になることを、何でも検索</span><span class="sg-head-note">治療・症状・料金・予約・アクセスなど</span></span>
        <button class="sg-close" type="button" aria-label="検索画面を閉じる">${closeSvg}</button>
      </header>
      <div class="sg-body">
        <p class="sg-lead">施術名が分からなくても大丈夫です。受診前に気になることを、普段の言葉で入力してください。</p>
        <form class="sg-form" role="search">
          <label for="${ROOT_ID}-input" style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0">気になることを入力</label>
          <input class="sg-input" id="${ROOT_ID}-input" type="search" autocomplete="off" enterkeyhint="search" placeholder="例：子連れ、顔のくすみ、駐車場">
          <button class="sg-submit" type="submit">検索</button>
        </form>
        <div class="sg-quick" aria-label="検索例"></div>
        <p class="sg-status" role="status" aria-live="polite" hidden></p>
        <div class="sg-answers"></div>
        <div class="sg-results"></div>
        <div class="sg-consents"></div>
        <p class="sg-foot">予約のお問い合わせはLINEで承ります。医学的な質問や個別の症状・使用方法については医師の診察が必要なため、診察時に直接お尋ねください。</p>
      </div>
    </section>
    <button class="sg-launcher" type="button" aria-expanded="false" aria-label="気になることを検索する">
      <span class="sg-launcher-icon">${searchSvg}</span>
      <span class="sg-launcher-copy"><span class="sg-launcher-title">何でも検索</span><span class="sg-launcher-sub">お悩み・治療・受診前後の疑問・ゼオスキン</span></span>
    </button>`;

  document.head.appendChild(style);
  document.body.appendChild(root);

  const panel = root.querySelector('.sg-panel');
  const launcher = root.querySelector('.sg-launcher');
  const closeButton = root.querySelector('.sg-close');
  const form = root.querySelector('.sg-form');
  const input = root.querySelector('.sg-input');
  const submit = root.querySelector('.sg-submit');
  const quickArea = root.querySelector('.sg-quick');
  const status = root.querySelector('.sg-status');
  const answersArea = root.querySelector('.sg-answers');
  const resultsArea = root.querySelector('.sg-results');
  const consentsArea = root.querySelector('.sg-consents');

  const setOpen = open => {
    root.classList.toggle('is-open', open);
    launcher.setAttribute('aria-expanded', String(open));
    panel.setAttribute('aria-hidden', String(!open));
    if (open) setTimeout(() => input.focus(), 80);
  };

  const setStatus = (text, loading = false) => {
    status.hidden = !text;
    status.textContent = text;
    submit.disabled = loading;
    submit.textContent = loading ? '検索中' : '検索';
  };

  const parseSearchResults = html => {
    const doc = new DOMParser().parseFromString(html, 'text/html');
    const selectors = ['#blog_list article.item a.link', '#archive_blog article.item a.link', 'main article a[href]'];
    let links = [];
    for (const selector of selectors) {
      links = Array.from(doc.querySelectorAll(selector));
      if (links.length) break;
    }
    return links.map(link => ({
      title: cleanText(link.querySelector('h2,h3,.title')?.textContent || link.textContent),
      description: cleanText(link.querySelector('.excerpt,.desc,p')?.textContent || ''),
      url: link.href
    })).filter(item => item.title && item.url.startsWith(location.origin));
  };

  const fetchOneSearch = async query => {
    const key = normalize(query);
    const cached = requestCache.get(key);
    if (cached && Date.now() - cached.time < CACHE_TTL) return cached.items;
    const url = new URL(`${location.origin}/`);
    url.searchParams.set('s', query);
    url.searchParams.set('ishida_guide_search', '1');
    const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'text/html' } });
    if (!response.ok) throw new Error(`Search failed: ${response.status}`);
    const items = parseSearchResults(await response.text());
    requestCache.set(key, { time: Date.now(), items });
    return items;
  };

  const fetchConsentGuide = async query => {
    try {
      const url = new URL(`${location.origin}/wp-json/ishida-guide/v1/consent-search`);
      url.searchParams.set('q', query);
      const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
      if (!response.ok) return null;
      const data = await response.json();
      return data && data.available ? data : null;
    } catch (error) {
      console.warn('[Ishida consent guide]', error);
      return null;
    }
  };


  const filterIntentResults = (items, matchedIntents) => {
    const isHairRemoval = matchedIntents.some(intent => intent.id === 'treatment-hair-removal');
    if (!isHairRemoval) return items;
    return items.filter(item => {
      const text = normalize((item.title || '') + ' ' + (item.description || ''));
      const url = String(item.url || '').toLowerCase();
      return !text.includes(normalize('イソトレチノイン'))
        && !text.includes(normalize('体臭'))
        && !text.includes(normalize('匂いケア'))
        && !url.includes('/service/isotretinoin/')
        && !url.includes('/body-odor/');
    });
  };

  const resultCategoryPriority = item => {
    const url = String(item.url || '').toLowerCase();
    const title = normalize(item.title || '');
    const isZeo = url.includes('/service/zoskinhealth/')
      || title.includes(normalize('ゼオスキン'))
      || title.includes(normalize('ZO SKIN'));
    if (isZeo) return 2;
    if (url.includes('/service/') || url.includes('/theme/') || url.includes('/concern/')) return 0;
    return 1;
  };

  const rankResults = (query, matchedIntents, groups) => {
    const queryText = normalize(query);
    const intentTerms = matchedIntents.flatMap(intent => intent.terms).map(normalize);
    const seen = new Map();
    groups.flat().forEach((item, sourceIndex) => {
      if (seen.has(item.url)) return;
      const haystack = normalize(`${item.title}${item.description}`);
      let score = Math.max(0, 35 - sourceIndex * 4);
      if (haystack.includes(queryText)) score += 70;
      score += Math.round(diceSimilarity(queryText, item.title) * 50);
      intentTerms.forEach(term => { if (term && haystack.includes(term)) score += 8; });
      seen.set(item.url, { ...item, score });
    });
    return Array.from(seen.values()).sort((a, b) => {
      const categoryDifference = resultCategoryPriority(a) - resultCategoryPriority(b);
      return categoryDifference || b.score - a.score;
    }).slice(0, RESULT_LIMIT);
  };
  const renderAnswers = (matchedIntents, query) => {
    answersArea.replaceChildren();
    const explicitBodyRequest = /ボディ|身体|からだ|body/i.test(String(query || ''));
    matchedIntents.filter(intent => intent.answer && (intent.id !== 'body-emulsion' || explicitBodyRequest)).slice(0, 2).forEach(intent => {
      const card = document.createElement('section');
      card.className = 'sg-answer';
      const label = document.createElement('span');
      label.className = 'sg-answer-label';
      label.textContent = 'CLINIC GUIDE';
      const title = document.createElement('strong');
      title.className = 'sg-answer-title';
      title.textContent = intent.label;
      const text = document.createElement('p');
      text.className = 'sg-answer-text';
      text.textContent = intent.answer;
      card.append(label, title, text);
      answersArea.appendChild(card);
    });
  };

  const sanitizeConsentText = value => String(value || '')
    .replace(/20\d{2}\s*[.\/年-]\s*\d{1,2}(?:\s*[.\/月-]\s*\d{1,2}\s*日?)?/g, '')
    .replace(/(?:ver(?:sion)?|v)\s*\d+(?:\.\d+)*/gi, '')
    .replace(/(?:改訂|改定)\s*(?:版)?/g, '')
    .replace(/[／\/]\s*(?=[／\/]|$)/g, '')
    .replace(/\s{2,}/g, ' ')
    .trim();


  const summarizeConsentText = (value, query) => {
    const clean = sanitizeConsentText(value)
      .replace(/[●■◆◇▶▷]/g, ' ')
      .replace(/(?:^|\s)[・※]+/g, ' ')
      .replace(/\s{2,}/g, ' ')
      .trim();
    if (!clean) return '';

    const queryText = normalize(query);
    const focusTokens = [
      'テープ', '軟膏', '洗顔', '入浴', '化粧', 'メイク', '日焼け', '運動', '飲酒',
      '痛み', '腫れ', '赤み', '内出血', '乾燥', '皮むけ', 'つっぱり', '小じわ',
      '頻度', '間隔', '回数', '妊娠', '授乳', '薬', '休薬', '開始', 'いつから',
      '副作用', 'リスク', '効果', '持続', '料金'
    ].filter(token => queryText.includes(normalize(token)));

    const sentences = clean
      .replace(/([。！？!?])\s*/g, '$1\n')
      .split(/\n+/)
      .map(sentence => sentence.trim())
      .filter(sentence => sentence.length >= 8);

    const ranked = sentences.map((sentence, index) => {
      const normalizedSentence = normalize(sentence);
      const tokenScore = focusTokens.reduce((score, token) => score + (normalizedSentence.includes(normalize(token)) ? 30 : 0), 0);
      const similarityScore = Math.round(diceSimilarity(queryText, normalizedSentence) * 20);
      return { sentence, index, score: tokenScore + similarityScore };
    }).sort((a, b) => b.score - a.score || a.index - b.index);

    let chosen = ranked.filter(item => item.score > 0).slice(0, 3);
    if (!chosen.length) chosen = ranked.slice(0, 2);
    chosen.sort((a, b) => a.index - b.index);

    let summary = chosen.map(item => item.sentence).join(' ');
    const maxLength = 260;
    if (summary.length > maxLength) {
      const clauses = summary
        .replace(/([、。])\s*/g, '$1\n')
        .split(/\n+/)
        .map(clause => clause.trim())
        .filter(Boolean);
      let shortened = '';
      clauses.forEach(clause => {
        if (shortened.length >= maxLength - 20) return;
        if ((shortened + clause).length <= maxLength - 10) shortened += clause;
      });
      summary = shortened || summary.slice(0, maxLength - 10);
      summary = summary.replace(/[、。\s]+$/, '') + '…。';
    }
    return '同意書の該当箇所を要約すると、' + summary;
  };

  const appendConsentGuide = (data, query) => {
    if (!data) return;
    const addCard = (labelText, titleText, bodyText, urgent = false, summarize = false) => {
      const card = document.createElement('section');
      card.className = `sg-answer${urgent ? ' sg-answer-urgent' : ''}`;
      const label = document.createElement('span');
      label.className = 'sg-answer-label';
      label.textContent = labelText;
      const title = document.createElement('strong');
      title.className = 'sg-answer-title';
      title.textContent = sanitizeConsentText(titleText);
      const body = document.createElement('p');
      body.className = 'sg-answer-text';
      body.textContent = summarize ? summarizeConsentText(bodyText, query) : sanitizeConsentText(bodyText);
      card.append(label, title, body);
      consentsArea.appendChild(card);
    };
    if (data.urgent) {
      addCard('SAFETY GUIDE', '症状について', data.message, true);
      return;
    }
    if (data.needs_clarification) {
      addCard('CONSENT GUIDE', '施術名を確認してください', '施術によってご案内が異なります。受けた、または受ける予定の施術名も一緒に入力してください。');
      return;
    }
    (data.results || []).slice(0, 2).forEach(item => {
      addCard('CONSENT GUIDE', item.title || '施術後のご案内', item.answer || '', false, true);
    });
  };

  const renderResults = (query, items) => {
    resultsArea.replaceChildren();
    if (!items.length) {
      const empty = document.createElement('div');
      empty.className = 'sg-empty';
      empty.textContent = '予約のお問い合わせはLINEで承ります。医学的な質問や個別の症状・使用方法については医師の診察が必要なため、診察時に直接お尋ねください。';
      resultsArea.appendChild(empty);
      return;
    }
    items.forEach(item => {
      const link = document.createElement('a');
      link.className = 'sg-result';
      link.href = item.url;
      const copy = document.createElement('span');
      const kind = document.createElement('span');
      kind.className = 'sg-result-kind';
      kind.textContent = 'RELATED PAGE';
      const title = document.createElement('span');
      title.className = 'sg-result-title';
      title.textContent = item.title;
      copy.append(kind, title);
      if (item.description) {
        const desc = document.createElement('span');
        desc.className = 'sg-result-desc';
        desc.textContent = item.description;
        copy.appendChild(desc);
      }
      const arrow = document.createElement('span');
      arrow.className = 'sg-result-arrow';
      arrow.innerHTML = arrowSvg;
      link.append(copy, arrow);
      resultsArea.appendChild(link);
    });
  };

  const search = async query => {
    const text = String(query || '').trim();
    if (!text) return;
    input.value = text;
    resultsArea.before(answersArea);
    answersArea.replaceChildren();
    resultsArea.replaceChildren();
    consentsArea.replaceChildren();
    let matchedIntents = findIntents(text);
    const normalizedSearchText = normalize(text);
    const isExplicitBodyQuery = ['ボディ', '体', 'からだ', 'body'].some(term => normalizedSearchText.includes(normalize(term)));
    if (text.includes('顔') || !isExplicitBodyQuery) matchedIntents = matchedIntents.filter(intent => intent.id !== 'body-emulsion');
    const mappedQuestionGuide = buildQuestionGuide(text, matchedIntents);
    const suppressRelatedResults = matchedIntents.some(intent => intent.suppressResults);
    renderAnswers(matchedIntents, text);
    if (text.includes('顔') || !isExplicitBodyQuery) {
      Array.from(answersArea.children).forEach(card => {
        if (card.textContent.includes('ボディエマルジョン')) card.remove();
      });
    }
    const searchTerms = [text, ...matchedIntents.flatMap(intent => intent.searches)].filter(Boolean)
      .filter((term, index, array) => array.findIndex(other => normalize(other) === normalize(term)) === index)
      .slice(0, 4);
    setStatus(`「${text}」について院内サイトを確認しています…`, true);
    try {
      const [groups, consentGuide] = await Promise.all([
        Promise.all(searchTerms.map(fetchOneSearch)),
        fetchConsentGuide(text)
      ]);
      const hasZeoProduct = matchedIntents.some(intent => intent.id.startsWith('zeo-product-'));
      const hasConcreteLocalAnswer = matchedIntents.some(intent => Boolean(intent.answer));
      const rankedItems = filterIntentResults(rankResults(text, matchedIntents, groups), matchedIntents);
      const questionGuide = mappedQuestionGuide || buildResultQuestionGuide(text, rankedItems);
      const items = prioritizeQuestionGuide(rankedItems, questionGuide);
      const redundantClarification = consentGuide?.needs_clarification && (hasConcreteLocalAnswer || items.length);
      const bareTreatmentQuery = matchedIntents.some(intent => intent.kind === 'treatment' && intent.terms.some(term => normalize(term) === normalize(text)));
      if (!suppressRelatedResults && !hasZeoProduct && !redundantClarification && !bareTreatmentQuery) appendConsentGuide(consentGuide, text);
      setStatus(answersArea.children.length || items.length || consentsArea.children.length ? `「${text}」についてのご案内` : `「${text}」に一致する案内が見つかりませんでした`);
      if (suppressRelatedResults) resultsArea.replaceChildren();
      else renderResults(text, items);
    } catch (error) {
      console.error('[Ishida guide search]', error);
      if (answersArea.children.length) {
        setStatus(`「${text}」についてのご案内`);
        resultsArea.replaceChildren();
      } else {
        setStatus('検索結果を取得できませんでした。通常の検索またはLINEをご利用ください。');
        renderResults(text, mappedQuestionGuide ? [mappedQuestionGuide] : []);
      }
    }
  };

  launcher.addEventListener('click', () => setOpen(!root.classList.contains('is-open')));
  closeButton.addEventListener('click', () => setOpen(false));
  form.addEventListener('submit', event => { event.preventDefault(); search(input.value); });
  document.addEventListener('keydown', event => { if (event.key === 'Escape' && root.classList.contains('is-open')) setOpen(false); });
  ['子連れで行けますか', '顔のくすみ', '肌育注射', '駐車場', '料金'].forEach(label => {
    const button = document.createElement('button');
    button.type = 'button';
    button.textContent = label;
    button.addEventListener('click', () => search(label));
    quickArea.appendChild(button);
  });
  setOpen(false);
};

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', ishidaSiteGuideBoot, { once: true });
} else {
  ishidaSiteGuideBoot();
}
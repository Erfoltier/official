/*
 * ゼオスキン（医療機関専売品）チェックアウトゲート
 * カートにゼオスキン商品があるとき、「ご購入手続きへ」を押すと購入方法を確認する。
 *  - 購入パスワード：パスワードを確認し、注文の「追加情報」に記録する
 *  - カウンセリング前に購入：3つの同意を必須にし、注文の「追加情報」に購入区分と同意日時を記録する。
 *    ゼオスキン商品には「ご購入条件」を付け、決済画面の注文内容にも条件が表示されるようにする
 * パスワード欄がないページ（カート通知・カートドロワー）からはカートページへ移動させる。
 */
(function () {
  if (window.__zoCheckoutGate) return;
  window.__zoCheckoutGate = true;

  var DEFAULT_VENDOR = 'ZO SKIN HEALTH';
  var ATTR_PASSWORD = '購入パスワード';
  var ATTR_MODE = '購入区分';
  var ATTR_CONSENT = 'カウンセリング前購入の同意';
  var MODE_PASSWORD = '購入パスワード';
  var MODE_PRE = 'カウンセリング前購入';
  var PROP_CONDITION = 'ご購入条件';
  var passing = false;

  function sha256Hex(text) {
    var data = new TextEncoder().encode(text);
    return crypto.subtle.digest('SHA-256', data).then(function (buf) {
      return Array.prototype.map
        .call(new Uint8Array(buf), function (b) {
          return ('0' + b.toString(16)).slice(-2);
        })
        .join('');
    });
  }

  function cartRoot() {
    return (window.routes && window.routes.cart_url) || '/cart';
  }

  function postJSON(path, body) {
    return fetch(cartRoot() + path, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify(body),
    }).then(function (r) {
      if (!r.ok) throw new Error('cart update failed');
      return r.json();
    });
  }

  function getCart() {
    return fetch(cartRoot() + '.js', { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(function (r) {
      return r.json();
    });
  }

  function isTarget(item, vendor) {
    return (item.vendor || '').trim().toLowerCase() === vendor.trim().toLowerCase() || /^(revision|リビジョン)/i.test((item.vendor || '').trim()) || /^【リビジョン/.test(item.product_title || item.title || '');
  }

  // ゼオスキン商品の「ご購入条件」を付け外しする（他の追加情報は残す）。1行ずつ順番に更新する。
  function syncConditions(cart, vendor, condition) {
    var chain = Promise.resolve();
    cart.items.forEach(function (item, index) {
      var props = {};
      var current = item.properties || {};
      Object.keys(current).forEach(function (k) {
        if (k !== PROP_CONDITION && current[k] !== null && current[k] !== '') props[k] = current[k];
      });
      var want = isTarget(item, vendor) && condition ? condition : null;
      var has = current[PROP_CONDITION] || null;
      if (want === has) return;
      if (want) props[PROP_CONDITION] = want;
      chain = chain.then(function () {
        return postJSON('/change.js', { line: index + 1, quantity: item.quantity, properties: props });
      });
    });
    return chain;
  }

  function showError(gate, message, focusEl) {
    var el = gate.querySelector('#ZoGateError');
    if (el) {
      el.textContent = message;
      el.hidden = false;
    }
    if (focusEl) {
      focusEl.setAttribute('aria-invalid', 'true');
      focusEl.focus();
    }
  }

  function clearError(gate) {
    var el = gate.querySelector('#ZoGateError');
    if (el) {
      el.textContent = '';
      el.hidden = true;
    }
    gate.querySelectorAll('[aria-invalid]').forEach(function (n) {
      n.removeAttribute('aria-invalid');
    });
  }

  function currentMode(gate) {
    var checked = gate.querySelector('input[name="zo_mode"]:checked');
    return checked ? checked.value : 'password';
  }

  function updatePanels(gate) {
    var mode = currentMode(gate);
    gate.querySelectorAll('[data-zo-panel]').forEach(function (panel) {
      panel.hidden = panel.getAttribute('data-zo-panel') !== mode;
    });
  }

  function proceed(button) {
    var formId = button.getAttribute('form');
    var form = formId ? document.getElementById(formId) : button.form;
    passing = true;
    if (form && form.requestSubmit) {
      form.requestSubmit(button);
    } else if (form) {
      var hidden = document.createElement('input');
      hidden.type = 'hidden';
      hidden.name = 'checkout';
      form.appendChild(hidden);
      form.submit();
    } else {
      window.location.href = '/checkout';
    }
  }

  function pad(n) {
    return ('0' + n).slice(-2);
  }

  function nowLabel() {
    var d = new Date();
    return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
  }

  function handlePassword(gate, cart, vendor, button) {
    var expected = gate.dataset.hash;
    var input = gate.querySelector('#ZoGatePassword');
    if (!expected || !input) {
      showError(gate, '現在、購入パスワードでのご購入は受け付けておりません。');
      return;
    }
    var value = input.value.trim();
    if (!value) {
      showError(gate, '購入パスワードを入力してください。', input);
      return;
    }
    return sha256Hex(value).then(function (hash) {
      if (hash !== expected) {
        showError(gate, 'パスワードが正しくありません。カウンセリング時にお伝えした購入パスワードをご確認ください。', input);
        return;
      }
      clearError(gate);
      var attributes = {};
      attributes[ATTR_MODE] = MODE_PASSWORD;
      attributes[ATTR_PASSWORD] = value;
      attributes[ATTR_CONSENT] = '';
      return syncConditions(cart, vendor, null)
        .then(function () {
          return postJSON('/update.js', { attributes: attributes });
        })
        .then(function () {
          proceed(button);
        });
    });
  }

  function handlePre(gate, cart, vendor, button) {
    var boxes = gate.querySelectorAll('[data-zo-agree]');
    for (var i = 0; i < boxes.length; i++) {
      if (!boxes[i].checked) {
        showError(gate, 'カウンセリング前にご購入いただくには、3つの項目すべてに同意してください。', boxes[i]);
        return;
      }
    }
    clearError(gate);
    var attributes = {};
    attributes[ATTR_MODE] = MODE_PRE;
    attributes[ATTR_PASSWORD] = '';
    attributes[ATTR_CONSENT] = '3項目に同意（' + nowLabel() + '）';
    return syncConditions(cart, vendor, gate.dataset.condition)
      .then(function () {
        return postJSON('/update.js', { attributes: attributes });
      })
      .then(function () {
        proceed(button);
      });
  }

  function handle(button) {
    var gate = document.querySelector('[data-zo-gate]');
    var vendor = (gate && gate.dataset.vendor) || DEFAULT_VENDOR;

    getCart()
      .then(function (cart) {
        var needsGate = cart.items.some(function (item) {
          return isTarget(item, vendor);
        });
        if (!needsGate) {
          // ゼオスキンを外したカートに古い区分が残らないようにする
          if (cart.attributes && cart.attributes[ATTR_MODE]) {
            var reset = {};
            reset[ATTR_MODE] = '';
            reset[ATTR_PASSWORD] = '';
            reset[ATTR_CONSENT] = '';
            return postJSON('/update.js', { attributes: reset }).then(function () {
              proceed(button);
            });
          }
          return proceed(button);
        }

        if (!gate) {
          window.location.href = cartRoot();
          return;
        }

        if (currentMode(gate) === 'pre' && gate.dataset.preEnabled === 'true') {
          return handlePre(gate, cart, vendor, button);
        }
        return handlePassword(gate, cart, vendor, button);
      })
      .catch(function () {
        // 判定に失敗したときは安全側に倒してカートページへ
        window.location.href = cartRoot();
      });
  }

  document.addEventListener(
    'click',
    function (event) {
      if (passing) return;
      var button = event.target.closest('button[name="checkout"], input[name="checkout"]');
      if (!button) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      handle(button);
    },
    true
  );

  document.addEventListener(
    'keydown',
    function (event) {
      if (event.key !== 'Enter' || !event.target.matches('#ZoGatePassword')) return;
      event.preventDefault();
      var button = document.querySelector('#checkout, button[name="checkout"]');
      if (button) handle(button);
    },
    true
  );

  document.addEventListener('change', function (event) {
    var gate = event.target.closest && event.target.closest('[data-zo-gate]');
    if (!gate) return;
    if (event.target.name === 'zo_mode') updatePanels(gate);
    clearError(gate);
  });

  document.addEventListener('input', function (event) {
    if (!event.target.matches('#ZoGatePassword')) return;
    var gate = event.target.closest('[data-zo-gate]');
    if (gate) clearError(gate);
  });

  function init() {
    var gate = document.querySelector('[data-zo-gate]');
    if (gate) updatePanels(gate);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
  // カートの再描画でゲートが差し替わったときも表示を合わせる
  new MutationObserver(init).observe(document.documentElement, { childList: true, subtree: true });
})();

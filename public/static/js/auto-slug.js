/*
 * 后台通用：中文标题/名称 → 拼音 slug 即时生成
 * 依赖：/static/js/pinyin-pro.min.js（pinyinPro 全局对象，多音字词库）
 *
 * 规则：
 *   1. slug 框「绑定时已有值」→ 视为外部所有权（数据库已有 slug / 用户填过），全程不自动改写
 *   2. slug 框「绑定时为空」→ 持续跟随标题重算，中文输入法逐字上屏也能一路更新到完整词组
 *   3. 用户在 slug 框里手动敲过 → 永久交出控制权
 *
 * 历史 bug（已修）：旧实现是 `if (touched || s.value) return;`，
 * slug 一旦非空就永远不再更新。中文输入法逐字上屏时，第一个字符就把 slug 填满
 * （甚至填成拼音缓冲区里的字母，如「zhong」输入过程中的 "z"），
 * 之后所有字符都被这句 return 拦掉，slug 永远停在首字。
 */
(function () {
  /** 拼音库是否可用（可用时才有中文→拼音能力） */
  function hasPinyin() {
    return !!(window.pinyinPro && typeof window.pinyinPro.pinyin === 'function');
  }

  /** 拼音库是否加载失败（只在曾经可用、现在取不到时才算，用于给提示） */
  var warned = false;

  function toSlug(text) {
    text = (text || '').trim();
    if (!text) return '';
    var py = '';
    if (hasPinyin()) {
      try {
        py = window.pinyinPro.pinyin(text, { toneType: 'none', nonZh: 'consecutive' });
      } catch (e) { py = ''; }
    }
    py = (py || '').toLowerCase()
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '');
    // 降级：拼音库缺失时退回 ASCII 提取（纯中文标题得到空值，由后端 alphaDash 校验拦截）
    if (!py) {
      py = text.toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
    }
    return py;
  }

  /**
   * 绑定标题输入框与 slug 输入框
   * @param {string|Element} titleEl 标题/名称输入框元素或其 id
   * @param {string|Element} slugEl  slug 输入框元素或其 id
   * @param {object}  [opts]
   * @param {boolean} [opts.force]  为 true 时忽略「已有值」，强制跟随标题
   */
  window.autoSlug = function (titleEl, slugEl, opts) {
    var t = typeof titleEl === 'string' ? document.getElementById(titleEl) : titleEl;
    var s = typeof slugEl === 'string' ? document.getElementById(slugEl) : slugEl;
    if (!t || !s) return;

    opts = opts || {};

    // 绑定时 slug 已有值 → 不是「待生成」，而是外部已有 slug（数据库 / 用户先前填的）。
    // 编辑页与栏目行都靠这一条保证「绝不悄悄改掉线上 URL」。
    var touched = !opts.force && String(s.value || '').trim() !== '';
    var autoValue = '';      // 上一次由本脚本写入的值
    var composing = false;   // 中文输入法组字中（拼音缓冲区期间不生成）

    // slug 框被手动编辑 → 交出控制权。
    // 用「值是否等于脚本刚写的」来区分手敲与自动写，而不是「非空即锁定」。
    s.addEventListener('input', function () {
      if (s.value !== autoValue) { touched = true; }
    });

    // 组字事件是唯一可靠判据：中文输入法在组字期间 title 里是拼音缓冲区
    // （zhong→z、zhongguo→zhong…），此时生成会得到半成品并把 slug 锁死——
    // 这正是「slug 只出一个字母 z」的成因。
    // 不靠猜 title 内容判断缓冲区：纯英文标题也全是 ASCII，靠内容会误伤英文输入。
    // 组字结束时，浏览器可能把拼音缓冲区残留在 title 里（如「zhong」组字「中」后
    // title 里短暂是 "z中" 或 "zhong中"）。这些残留不是用户输入的内容，
    // 直接交给拼音库会被转成 z-zhong 这种脏 slug，所以先剥掉。
    function stripComposingTail(text) {
      var s = String(text || '');
      // 反复剥离：ASCII 片段 + 紧随其后的汉字（缓冲区在汉字前）
      var prev;
      do { prev = s; s = s.replace(/[a-z0-9]+(?=[^\x00-\x7F])/gi, ''); } while (s !== prev);
      return s.replace(/\s+$/, '');
    }

    function sync() {
      if (touched || composing) return;
      var v = toSlug(stripComposingTail(t.value));
      // 标题被清空时，把自动生成的 slug 一并清掉（同步为空，不是锁定）
      if (s.value !== v) { s.value = v; }
      autoValue = v;

      if (!v && String(t.value || '').trim() && !hasPinyin() && !warned) {
        warned = true;
        console.warn('[auto-slug] 拼音库 pinyin-pro 未加载，中文标题无法生成 slug，请检查 /static/js/pinyin-pro.min.js 是否可访问');
      }
    }

    if (t.addEventListener) {
      t.addEventListener('compositionstart', function () { composing = true; });
      t.addEventListener('compositionend', function () { composing = false; sync(); });
    }
    t.addEventListener('input', sync);

    // 暴露重置入口：需要「按当前标题重新生成」时可调用 window.autoSlug.reset(slugEl)
    window.autoSlug.reset = function (slugEl2) {
      var target = typeof slugEl2 === 'string' ? document.getElementById(slugEl2) : (slugEl2 || s);
      if (!target) return;
      touched = false;
      autoValue = '';
      if (target === s) { sync(); }
    };
  };

  /**
   * slug 实时 URL 预览：slug 一变，下方立即显示最终前台地址。
   * 解决「改完 slug 不知道 URL 长什么样」「顶部『查看页面』还是旧链接」两个问题。
   *
   * @param {string|Element} slugEl   slug 输入框
   * @param {string|Element} outEl    预览输出容器（可为 id；不存在则自动忽略）
   * @param {string|Object}  opts
   * @param {string}  opts.prefix     URL 前缀，如 '/article'
   * @param {Element} opts.linkEl     需要同步 href 的「查看页面」链接
   * @param {string}  opts.emptyHint  slug 为空时的占位文案
   */
  window.slugPreview = function (slugEl, outEl, opts) {
    var s = typeof slugEl === 'string' ? document.getElementById(slugEl) : slugEl;
    var o = typeof outEl === 'string' ? document.getElementById(outEl) : outEl;
    // 元素不存在（如 id 拼错、或该页面本就没有这个容器）时静默跳过，
    // 避免在模板里给任一可选容器报 ReferenceError 而拖垮整个编辑页
    if (!s || (typeof slugEl === 'string' && !document.getElementById(slugEl))) return;
    opts = opts || {};
    var prefix = opts.prefix || '';
    var emptyHint = opts.emptyHint || '保存后自动生成';
    var link = opts.linkEl || null;

    function href() {
      var v = String(s.value || '').trim();
      // 与后端一致：入库前会 strtolower，这里同步小写预览，避免所见非所得
      return v ? prefix + '/' + v.toLowerCase() : '';
    }

    function render() {
      var h = href();
      if (o) {
        if (h) {
          o.innerHTML = '<code>' + h.replace(/[<>&]/g, function (c) {
            return { '<': '&lt;', '>': '&gt;', '&': '&amp;' }[c];
          }) + '</code>';
          o.classList.remove('muted');
        } else {
          o.textContent = emptyHint;
          o.classList.add('muted');
        }
      }
      if (link) {
        if (h) { link.setAttribute('href', h); link.removeAttribute('aria-disabled'); }
        else { link.removeAttribute('href'); link.setAttribute('aria-disabled', 'true'); }
      }
    }

    if (o || link) {
      s.addEventListener('input', render);
      if (typeof s.addEventListener === 'function') { render(); }
      else { setTimeout(render, 0); }
    }
    return { render: render, href: href };
  };
})();

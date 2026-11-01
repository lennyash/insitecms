/* ===========================================================
   企业主题（enterprise）公共脚本
   ------------------------------------------------------------
   由 layout.html 通过 <script src="/theme-static/enterprise/assets/theme.js" defer></script>
   引入。只放全站共用的行为；单页专属逻辑留在对应模板的 {block name="js"} 里。

   注意：本文件不含任何模板变量，是纯静态资源，可被浏览器长期缓存。
   =========================================================== */

// 汉堡菜单
(function () {
  var burger = document.getElementById('burger');
  var mnav = document.getElementById('mobileNav');
  if (!burger || !mnav) return;
  burger.addEventListener('click', function () {
    var open = mnav.classList.toggle('open');
    burger.classList.toggle('open', open);
    burger.setAttribute('aria-expanded', open ? 'true' : 'false');
  });
  mnav.querySelectorAll('a').forEach(function (a) {
    a.addEventListener('click', function () {
      mnav.classList.remove('open');
      burger.classList.remove('open');
    });
  });
})();

// 滚动入场
(function () {
  var els = document.querySelectorAll('.reveal');
  if (!('IntersectionObserver' in window)) {
    els.forEach(function (el) { el.classList.add('in'); });
    return;
  }
  var io = new IntersectionObserver(function (es) {
    es.forEach(function (e, i) {
      if (e.isIntersecting) {
        setTimeout(function () { e.target.classList.add('in'); }, (i % 4) * 70);
        io.unobserve(e.target);
      }
    });
  }, { threshold: .1, rootMargin: '0px 0px -40px 0px' });
  els.forEach(function (el) { io.observe(el); });
})();

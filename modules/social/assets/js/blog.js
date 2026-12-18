(function () {
  var bar = document.querySelector('.blog-progress__bar');
  var article = document.querySelector('.blog-article');
  var tocLinks = document.querySelectorAll('.blog-toc a[href^="#"]');
  var headings = [];

  function updateProgress() {
    if (!bar || !article) return;
    var rect = article.getBoundingClientRect();
    var total = article.offsetHeight - window.innerHeight;
    var scrolled = Math.min(Math.max(-rect.top, 0), Math.max(total, 1));
    var pct = total > 0 ? (scrolled / total) * 100 : 100;
    bar.style.width = pct + '%';
  }

  function collectHeadings() {
    headings = [];
    tocLinks.forEach(function (a) {
      var id = (a.getAttribute('href') || '').replace(/^#/, '');
      if (!id) return;
      var el = document.getElementById(id);
      if (el) headings.push({ id: id, el: el, link: a });
    });
  }

  function updateSpy() {
    if (!headings.length) return;
    var active = headings[0].id;
    var y = window.scrollY + 120;
    for (var i = 0; i < headings.length; i++) {
      var top = headings[i].el.getBoundingClientRect().top + window.scrollY;
      if (top <= y) active = headings[i].id;
    }
    headings.forEach(function (h) {
      if (h.id === active) h.link.setAttribute('aria-current', 'true');
      else h.link.removeAttribute('aria-current');
      h.link.classList.toggle('is-active', h.id === active);
    });
  }

  function onScroll() {
    updateProgress();
    updateSpy();
  }

  collectHeadings();
  window.addEventListener('scroll', onScroll, { passive: true });
  window.addEventListener('resize', onScroll);
  onScroll();

  // Simple full-size viewer for .blog-lightbox (no external JS).
  var overlay = null;
  document.addEventListener('click', function (ev) {
    var a = ev.target && ev.target.closest ? ev.target.closest('a.blog-lightbox') : null;
    if (!a) return;
    var href = a.getAttribute('href');
    if (!href) return;
    ev.preventDefault();
    if (!overlay) {
      overlay = document.createElement('div');
      overlay.className = 'blog-lightbox-overlay';
      overlay.setAttribute('role', 'dialog');
      overlay.innerHTML = '<button type="button" class="blog-lightbox-close" aria-label="Close">×</button><img alt="">';
      document.body.appendChild(overlay);
      overlay.addEventListener('click', function (e) {
        if (e.target === overlay || (e.target.classList && e.target.classList.contains('blog-lightbox-close'))) {
          overlay.classList.remove('is-open');
        }
      });
      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && overlay.classList.contains('is-open')) {
          overlay.classList.remove('is-open');
        }
      });
    }
    var img = overlay.querySelector('img');
    img.src = href;
    img.alt = (a.querySelector('img') && a.querySelector('img').alt) || '';
    overlay.classList.add('is-open');
  });
})();

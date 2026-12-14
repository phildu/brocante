// Loupe de fiche produit, à la manière des grandes boutiques en ligne (ordinateur) : au survol du visuel, un cadre suit
// la souris et la zone visée s'affiche agrandie dans un panneau à côté de la galerie. Sans effet au doigt.
(function () {
  if (!window.matchMedia || !window.matchMedia('(hover: hover) and (pointer: fine)').matches) return;
  var main = document.querySelector('.product-gallery .pg-main');
  if (!main) return;
  var ZOOM = 2.5;

  function box(cls) {
    var n = document.createElement('div');
    n.className = cls;
    n.setAttribute('aria-hidden', 'true');
    n.style.cssText = 'position:fixed;display:none;pointer-events:none;';
    document.body.appendChild(n);
    return n;
  }
  var lens = box('loupe-lens'), pane = box('loupe-pane');
  lens.style.cssText += 'z-index:60;border:1px solid rgba(0,0,0,.45);background:rgba(255,255,255,.28);';
  pane.style.cssText += 'z-index:61;border:1px solid rgba(0,0,0,.2);box-shadow:0 8px 30px rgba(0,0,0,.25);background:#fff no-repeat;';

  function hide() { lens.style.display = pane.style.display = 'none'; }

  // Surface réellement occupée par l'image (object-fit: contain laisse des marges).
  function drawn(img) {
    var r = img.getBoundingClientRect();
    var s = Math.min(r.width / img.naturalWidth, r.height / img.naturalHeight);
    var w = img.naturalWidth * s, h = img.naturalHeight * s;
    return { left: r.left + (r.width - w) / 2, top: r.top + (r.height - h) / 2, width: w, height: h };
  }

  main.addEventListener('mousemove', function (e) {
    var img = main.querySelector('.pg-slide.is-active img');
    if (!img || !img.naturalWidth || e.target.closest('button')) return hide();
    var d = drawn(img);
    if (e.clientX < d.left || e.clientX > d.left + d.width || e.clientY < d.top || e.clientY > d.top + d.height) return hide();

    // Le panneau se place à droite de la galerie ; faute de place, à gauche.
    var m = main.getBoundingClientRect();
    var right = window.innerWidth - m.right - 24, left = m.left - 24;
    var room = Math.max(right, left);
    if (room < 220) return hide();
    var size = Math.min(room, window.innerHeight - 24, 560);
    pane.style.width = pane.style.height = size + 'px';
    pane.style.left = (right >= left ? m.right + 12 : m.left - 12 - size) + 'px';
    pane.style.top = Math.max(12, Math.min(m.top, window.innerHeight - size - 12)) + 'px';

    var lw = Math.min(d.width, size / ZOOM), lh = Math.min(d.height, size / ZOOM);
    var x = Math.max(0, Math.min(d.width - lw, e.clientX - d.left - lw / 2));
    var y = Math.max(0, Math.min(d.height - lh, e.clientY - d.top - lh / 2));
    lens.style.width = lw + 'px';
    lens.style.height = lh + 'px';
    lens.style.left = d.left + x + 'px';
    lens.style.top = d.top + y + 'px';

    pane.style.backgroundImage = 'url("' + (img.currentSrc || img.src).replace(/"/g, '%22') + '")';
    pane.style.backgroundSize = d.width * ZOOM + 'px ' + d.height * ZOOM + 'px';
    pane.style.backgroundPosition = -x * ZOOM + 'px ' + -y * ZOOM + 'px';
    lens.style.display = pane.style.display = 'block';
  });
  main.addEventListener('mouseleave', hide);
  window.addEventListener('scroll', hide, { passive: true });
})();

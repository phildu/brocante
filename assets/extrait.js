// Fenêtre « Lire / Écouter / Voir un extrait » des fiches livres, disques, CD et DVD.
(function () {
  if (window.__extrait) return;
  window.__extrait = true;

  function el(tag, attrs, text) {
    var n = document.createElement(tag);
    for (var k in attrs || {}) n.setAttribute(k, attrs[k]);
    if (text) n.textContent = text;
    return n;
  }
  function link(url, text) { return el('a', { href: url, target: '_blank', rel: 'noopener', 'class': 'btn btn-ghost' }, text); }

  function fill(body, d) {
    body.textContent = '';
    if (d.type === 'tracks') {
      var player = el('audio', { controls: '', preload: 'none', style: 'width:100%' });
      var list = el('ol', { style: 'max-height:40vh;overflow:auto;padding-left:1.6em' });
      d.tracks.forEach(function (t) {
        var b = el('button', { type: 'button', style: 'background:none;border:0;padding:5px 0;font:inherit;color:inherit;cursor:pointer;text-align:left' }, t.title);
        b.addEventListener('click', function () {
          list.querySelectorAll('button').forEach(function (o) { o.style.fontWeight = ''; });
          b.style.fontWeight = '700';
          player.src = t.url;
          player.play();
        });
        var li = el('li');
        li.appendChild(b);
        list.appendChild(li);
      });
      player.src = d.tracks[0].url;
      body.append(player, list);
      var credit = el('p');
      credit.appendChild(d.url ? el('a', { href: d.url, target: '_blank', rel: 'noopener' }, d.text) : el('span', {}, d.text));
      body.appendChild(credit);
    } else if (d.type === 'text') {
      body.appendChild(el('blockquote', { style: 'margin:0;white-space:pre-line;max-height:50vh;overflow:auto;line-height:1.6' }, d.text));
      if (d.url) body.appendChild(link(d.url, 'En voir plus'));
    } else if (d.type === 'frame') {
      body.appendChild(el('iframe', { src: d.url, style: 'width:100%;height:min(360px,60vh);border:0', allow: 'encrypted-media; fullscreen', allowfullscreen: '' }));
    } else if (d.type === 'audio' || d.type === 'video') {
      body.appendChild(el(d.type, { src: d.url, controls: '', style: 'width:100%' }));
    } else if (d.type === 'link') {
      body.appendChild(link(d.url, d.text || 'Ouvrir l’extrait'));
    } else {
      body.appendChild(el('p', {}, 'Aucun extrait n’est disponible pour cet article.'));
    }
  }

  document.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-extrait]');
    if (!btn) return;
    var dlg = el('dialog', { style: 'width:min(560px,92vw);border:0;border-radius:12px;padding:20px' });
    var head = el('div', { style: 'display:flex;gap:12px;justify-content:space-between;align-items:start' });
    var title = el('strong', {}, btn.textContent);
    var close = el('button', { type: 'button', 'class': 'btn-small', 'aria-label': 'Fermer' }, '✕');
    var body = el('div', { style: 'margin-top:14px', 'aria-live': 'polite' }, 'Recherche de l’extrait…');
    head.append(title, close);
    dlg.append(head, body);
    document.body.appendChild(dlg);
    close.addEventListener('click', function () { dlg.close(); });
    dlg.addEventListener('click', function (ev) { if (ev.target === dlg) dlg.close(); });
    dlg.addEventListener('close', function () { dlg.remove(); });   // retirer la fenêtre arrête le son
    dlg.showModal();
    fetch((window.APP_BASE || '') + '/extrait.php?ref=' + encodeURIComponent(btn.dataset.extrait))
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.title) title.textContent = d.title;
        fill(body, d);
      })
      .catch(function () { body.textContent = 'La recherche a échoué. Réessayez dans un instant.'; });
  });
})();

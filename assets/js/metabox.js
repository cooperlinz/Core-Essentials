jQuery(function ($) {
  'use strict';
  var C = window.CE_SEO_META || {};
  var $t = $('#ce_seo_title'), $d = $('#ce_seo_desc'), $k = $('#ce_seo_kw');
  if (!$t.length) return;

  function ed() { try { return wp.data.select('core/editor'); } catch (e) { return null; } }
  function postTitle() { var e = ed(); if (e && e.getEditedPostAttribute) { var t = e.getEditedPostAttribute('title'); if (typeof t === 'string') return t; } return $('#title').val() || ''; }
  function postSlug() { var e = ed(); if (e && e.getEditedPostAttribute) { var s = e.getEditedPostAttribute('slug'); if (typeof s === 'string') return s; } return $('#post_name').val() || $('#editable-post-name-full').text() || ''; }
  function postHtml() {
    var e = ed(); if (e && e.getEditedPostContent) { var c = e.getEditedPostContent(); if (typeof c === 'string') return c; }
    if (window.tinyMCE && tinyMCE.get('content') && !tinyMCE.get('content').isHidden()) return tinyMCE.get('content').getContent();
    return $('#content').val() || '';
  }
  function text(html) { return new DOMParser().parseFromString('<!doctype html><body>' + html, 'text/html').body.textContent.replace(/\s+/g, ' ').trim(); }
  function esc(s) { return $('<div>').text(s).html().replace(/"/g, '&quot;'); }

  function counter($el, $out, min, max) {
    var n = $el.val().length; if (!$out.length) return;
    $out.text(n ? n + ' characters' : '').css('color', !n ? '' : (n >= min && n <= max ? '#0f8a5f' : '#b26a00'));
  }

  function run() {
    var title = postTitle(), html = postHtml(), body = text(html), kw = ($k.val() || '').trim().toLowerCase();
    var seoTitle = $t.val().trim() || (C.tpl || '%title%').replace(/%title%/g, title).replace(/%sitename%/g, C.sitename).replace(/%tagline%/g, C.tagline).replace(/%sep%/g, C.sep).replace(/%[a-z]+%/g, '').replace(/\s+/g, ' ').trim();
    var desc = $d.val().trim() || body.slice(0, 155);
    var slug = postSlug();

    $('#ce-snip-url').text((C.home || '').replace(/^https?:\/\//, '') + (slug ? slug + '/' : ''));
    $('#ce-snip-title').text(seoTitle || 'Untitled');
    $('#ce-snip-desc').text(desc || 'Add a meta description to control this snippet.');
    counter($t, $('#ce-c-title'), 30, 60); counter($d, $('#ce-c-desc'), 70, 160);

    var words = body ? body.split(' ').length : 0, checks = [], score = 0, max = 0;
    function add(state, msg) { checks.push([state, msg]); max++; score += state === 'good' ? 1 : (state === 'ok' ? 0.5 : 0); }
    var tl = seoTitle.length;
    add(tl >= 30 && tl <= 60 ? 'good' : (tl ? 'ok' : 'bad'), tl ? 'SEO title is ' + tl + ' characters' + (tl >= 30 && tl <= 60 ? '.' : '. Aim for 30 to 60.') : 'Add an SEO title.');
    var dl = $d.val().trim().length;
    add(dl >= 70 && dl <= 160 ? 'good' : (dl ? 'ok' : 'bad'), dl ? 'Meta description is ' + dl + ' characters' + (dl >= 70 && dl <= 160 ? '.' : '. Aim for 70 to 160.') : 'Write a meta description. Search engines may otherwise pick random text.');
    add(words >= 300 ? 'good' : (words >= 150 ? 'ok' : 'bad'), 'The content has ' + words + ' words' + (words >= 300 ? '.' : '. Longer, useful content tends to rank better (300+).'));
    add(/<h[2-3][\s>]/i.test(html) ? 'good' : 'ok', /<h[2-3][\s>]/i.test(html) ? 'Subheadings break up the content.' : 'Add H2 or H3 subheadings to structure the page.');
    var imgs = (html.match(/<img\b[^>]*>/gi) || []);
    if (imgs.length) { var noAlt = imgs.filter(function (i) { return !/alt="[^"]+"/i.test(i); }).length; add(noAlt ? 'ok' : 'good', noAlt ? noAlt + ' image(s) have no alt text.' : 'All images have alt text.'); }
    add(/<a\b[^>]*href=["'](?:\/|https?:\/\/(?:www\.)?[^"']*)/i.test(html) ? 'good' : 'ok', /<a\b/i.test(html) ? 'The content contains links.' : 'Add a link to a related page or post.');

    if (kw) {
      var count = (body.toLowerCase().match(new RegExp(kw.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'g')) || []).length;
      add(seoTitle.toLowerCase().indexOf(kw) > -1 ? 'good' : 'bad', seoTitle.toLowerCase().indexOf(kw) > -1 ? 'Focus keyword appears in the SEO title.' : 'Put the focus keyword in the SEO title.');
      add(desc.toLowerCase().indexOf(kw) > -1 ? 'good' : 'ok', desc.toLowerCase().indexOf(kw) > -1 ? 'Focus keyword appears in the description.' : 'Mention the focus keyword in the meta description.');
      add(body.slice(0, 600).toLowerCase().indexOf(kw) > -1 ? 'good' : 'ok', body.slice(0, 600).toLowerCase().indexOf(kw) > -1 ? 'Focus keyword is used in the opening.' : 'Use the focus keyword in the first paragraph.');
      add(slug.indexOf(kw.replace(/\s+/g, '-')) > -1 ? 'good' : 'ok', slug.indexOf(kw.replace(/\s+/g, '-')) > -1 ? 'Focus keyword is in the URL.' : 'Consider using the focus keyword in the URL.');
      var dens = words ? count / words * 100 : 0;
      add(dens >= 0.5 && dens <= 2.5 ? 'good' : 'ok', 'Keyword used ' + count + ' time(s), about ' + dens.toFixed(1) + '% of the text.' + (dens > 2.5 ? ' That may look like stuffing.' : ''));
    }
    $('#ce-checklist').html(checks.map(function (c) { return '<li class="' + c[0] + '">' + esc(c[1]) + '</li>'; }).join(''));
    var pct = Math.round(score / max * 100);
    $('#ce-score').attr('class', 'ce-score ' + (pct >= 75 ? 'is-good' : (pct >= 45 ? 'is-ok' : 'is-bad'))).html('<b>' + pct + '</b>');
    $('#ce-score-label').text(!kw ? 'Add a focus keyword for the full analysis.' : (pct >= 75 ? 'Looking good.' : (pct >= 45 ? 'Getting there. Review the orange items.' : 'Needs work. Start with the red items.')));
  }
  /* Re-run only after edits settle, instead of re-serialising the whole post every two seconds. */
  var timer = null;
  function soon() { clearTimeout(timer); timer = setTimeout(function () { if (!document.hidden) { run(); } }, 700); }
  $t.add($d).add($k).on('input', run);
  $(document).on('input change', '#title, #content, #post_name', soon);
  if (window.tinyMCE) { $(document).on('tinymce-editor-init', function (e, editor) { editor.on('input change undo redo SetContent', soon); }); }
  if (window.wp && wp.data && wp.data.subscribe) {
    var lastTitle = null, lastBlocks = null, lastSlug = null;
    wp.data.subscribe(function () {
      var e = ed(); if (!e || !e.getEditedPostAttribute) { return; }
      var be = wp.data.select('core/block-editor'), blocks = be && be.getBlocks ? be.getBlocks() : null;
      var t = e.getEditedPostAttribute('title'), s = e.getEditedPostAttribute('slug');
      if (t !== lastTitle || blocks !== lastBlocks || s !== lastSlug) { lastTitle = t; lastBlocks = blocks; lastSlug = s; soon(); }
    });
  }
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { soon(); } });
  run();
});

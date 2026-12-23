(function (wp) {
  if (!wp || !wp.plugins || !window.CE_DUP) return;
  var el = wp.element.createElement;
  var Item = (wp.editor && wp.editor.PluginMoreMenuItem) || (wp.editPost && wp.editPost.PluginMoreMenuItem);
  if (!Item) return;
  wp.plugins.registerPlugin('cooper-duplicate', {
    render: function () {
      return el(Item, { icon: 'admin-page', onClick: function () { window.location.href = window.CE_DUP.url; } }, 'Duplicate this item');
    }
  });
})(window.wp);

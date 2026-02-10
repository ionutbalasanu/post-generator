/**
 * Posts Generator – site analytics (pageview + engaged time)
 * Enqueue on front-end when site_analytics_enabled is true.
 */
(function () {
  if (typeof window.pgTrack !== 'undefined') return;
  var start = Date.now();
  var postId = typeof window.pgPostId !== 'undefined' ? window.pgPostId : 0;
  if (!postId) return;

  function send(engagedSeconds) {
    var xhr = new XMLHttpRequest();
    var url = typeof window.pgRestUrl !== 'undefined' ? window.pgRestUrl + '/track' : '';
    if (!url) return;
    xhr.open('POST', url, true);
    xhr.setRequestHeader('Content-Type', 'application/json');
    xhr.send(JSON.stringify({ wp_post_id: postId, engaged_seconds: engagedSeconds }));
  }

  function onVisibilityChange() {
    if (document.visibilityState === 'hidden') {
      var engaged = Math.round((Date.now() - start) / 1000);
      send(engaged);
    }
  }

  document.addEventListener('visibilitychange', onVisibilityChange);
  window.addEventListener('beforeunload', function () {
    var engaged = Math.round((Date.now() - start) / 1000);
    send(engaged);
  });

  send(0);
  window.pgTrack = true;
})();

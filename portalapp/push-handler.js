/*
 * push-handler.js — รับ push แล้วเด้งแจ้งเตือน แม้ปิดแอป/ปิดหน้าเว็บอยู่
 * วิธีใช้: เพิ่มบรรทัดนี้ไว้บนสุดของ service worker เดิม (sw.js)
 *     importScripts('push-handler.js');
 */

self.addEventListener('push', function (event) {
  var data = {};
  if (event.data) {
    try {
      data = event.data.json();
    } catch (e) {
      data = { body: event.data.text() };
    }
  }

  var title = data.title || 'MTTS';
  var targetUrl = data.url || 'nofitication.php';
  var iconUrl = data.icon || 'icon-512x512.png';
  var badgeUrl = data.badge || 'icon-512x512.png';

  var opts = {
    body: data.body || '',
    icon: iconUrl,
    badge: badgeUrl,
    data: {
      url: targetUrl
    }
  };

  if (data.tag) {
    opts.tag = data.tag;
  }
  if (typeof data.renotify === 'boolean') {
    opts.renotify = data.renotify;
  }
  if (typeof data.requireInteraction === 'boolean') {
    opts.requireInteraction = data.requireInteraction;
  }

  // iOS/Safari และเบราว์เซอร์ทั่วไปต้องเรียก showNotification ภายใน event.waitUntil
  event.waitUntil(
    self.registration.showNotification(title, opts)
  );
});

self.addEventListener('notificationclick', function (event) {
  event.notification.close();

  var rawUrl = (event.notification.data && event.notification.data.url) || 'nofitication.php';
  var targetUrl = new URL(rawUrl, self.registration.scope);
  var targetHref = targetUrl.href;

  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clientList) {
      for (var i = 0; i < clientList.length; i++) {
        var client = clientList[i];
        try {
          var clientUrl = new URL(client.url);
          if (clientUrl.pathname === targetUrl.pathname && 'focus' in client) {
            if (client.url !== targetHref && 'navigate' in client) {
              return client.navigate(targetHref).then(function (navClient) {
                return navClient ? navClient.focus() : client.focus();
              });
            }
            return client.focus();
          }
        } catch (err) {
          if (client.url === targetHref && 'focus' in client) {
            return client.focus();
          }
        }
      }

      if (self.clients.openWindow) {
        return self.clients.openWindow(targetHref);
      }
      return null;
    })
  );
});

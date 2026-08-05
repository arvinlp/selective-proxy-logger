=== Selective Proxy & HTTP Logger ===
Contributors: Arvin Loripour
Tags: proxy, http api, logging, curl
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 1.0.0

Routes selected WordPress HTTP API domains through an HTTP or SOCKS5 proxy and logs route/application results.

== Features ==
* Exact-domain and wildcard matching, such as *.wordpress.org
* HTTP/HTTPS CONNECT, SOCKS5 and SOCKS5H modes
* Optional proxy authentication
* Request log with route status, HTTP code, duration and error
* Test URL from WordPress admin
* Automatic log retention

== Important limitation ==
Only requests made through the WordPress HTTP API can be observed. Raw cURL calls or independent HTTP libraries used by third-party plugins may bypass this plugin.

== Installation ==
1. Upload and activate the plugin.
2. Open Selective Proxy > Settings.
3. Enter proxy information and one domain per line.
4. Save, then use the test request.

# Changelog

## 1.4.1 - 2026-12-05

- A server that answers and then cuts the connection without closing it properly (OpenSSL 3: "unexpected eof while reading") is no longer reported as an error: its HTTP code is used.
- New "Websites that block robots" setting: for the domains listed, a connection that is cut or gets no response is not reported. Real HTTP errors (404, 500…) still are.

## 1.4.0 - 2026-12-02

Fewer false alarms:

- Requests use HTTP/1.1: some servers reset HTTP/2 streams opened by robots ("stream reset by server").
- Default timeout raised from 10 to 20 seconds, with a shorter limit for the first HEAD request.
- A link that does not answer is tried a second time after a 2-second pause before it counts as an error.
- New "Pause between two links of the same website" setting (1 second by default), so a creator's anti-bot protection is not triggered.
- Common affiliate links are recognised without any setting: iDevAffiliate, Envato, ShareASale, CJ, Rakuten, /affiliate/ paths and tracking parameters (aff=, ref=, idev_id=…). Their redirects are no longer reported, unless they end on a homepage; errors still are.
- Redirects that only add a language code or index.php (/demo/ to /demo/index.php/en/) are no longer reported.

## 1.3.2 - 2026-12-01

- Joomla update server: new versions are offered in the extension update manager.
- The "Affiliate links that redirect" setting is now empty by default.

## 1.3.0

- Affiliate link entries can be URL prefixes as well as domains.

## 1.2.0

- Minimum delay between two checks of the same link.

## 1.1.0

- Checks the A, B and C links of the article Images and Links tab.

## 1.0.1

- Joomla 4.4 compatibility.

## 1.0.0

- First version.

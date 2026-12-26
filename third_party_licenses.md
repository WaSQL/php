# Third-party code in WaSQL

The [MIT license](license.md) covers WaSQL's own code. The repository also includes code written by other people. That code keeps its own license, and nothing in WaSQL's license changes it.

This list comes from the license notices found in the files on 2026-12-25. It may not be complete. The notice inside each file or folder is what counts.

## GPL

If you share a product that includes GPL code, the GPL may apply to more than that one piece. These are optional helpers, so you can delete any you don't use.

| Path | What it is | License |
| --- | --- | --- |
| `php/extras/libchart` | Libchart | GPL 3 or later |
| `php/extras/asciitable` | ASCII table | GPL 3 |
| `php/extras/woocommerce` | WooCommerce API client | GPL 3 or later |
| `php/extras/pdf/class.pdf2text.php` | PDF to text | GPL 2 or later |
| `php/extras/zipfile/CreateZipFile.inc.php` | Create zip file | GPL, no version given |
| `php/extras/merchants/authnet` | Authorize.Net class | GPL (see its `license.txt`) |
| `php/extras/phpmailer_old/extras/class.html2text.php` | HTML to text | GPL 2 or later |
| `php/extras/databases/mysqltuner.pl` | MySQLTuner | GPL 3 or later |
| `php/extras/databases/postgresqltuner.pl` | postgresqltuner | GPL 3 or later |

## LGPL and MPL

| Path | What it is | License |
| --- | --- | --- |
| `php/extras/phpmailer` | PHPMailer | LGPL 2.1 |
| `php/extras/amqp` | php-amqplib | LGPL 2.1 |
| `php/extras/qrcode` | PHP QR Code | LGPL 3 |
| `php/extras/geoip` | MaxMind GeoIP | LGPL 2.1 or later |
| `php/extras/phpmailer_old/extras/htmlfilter.php` | HTML filter | LGPL 2.1 or later |
| `php/extras/npf`, `php/extras/shipping_methods/npf` | NuSOAP | LGPL |
| `php/min-js.php` | JSMin+ | MPL 1.1, GPL 2 or LGPL 2.1, your choice |
| `wfiles/js/extras/dragresize.js` | DragResize | LGPL 2.1 or later |
| `wfiles/js/extras/enlighterjs.js`, `wfiles/css/extras/enlighterjs.css` | EnlighterJS | MPL 2.0 |
| `wfiles/js/extras/mojozoom.js` | MojoZoom | MPL |

## MIT, BSD, Apache and similar

| Path | What it is | License |
| --- | --- | --- |
| `php/Array2XML.php`, `php/XML2Array.php` | Array and XML converters | Apache 2.0 |
| `php/min-css.php` | CssMin | MIT |
| `php/json.lua`, `php/extras/json.lua` | json.lua | MIT |
| `php/extras/phpseclib`, `php/extras/phpseclib3` | phpseclib | MIT |
| `php/extras/merchants/stripe` | Stripe | MIT |
| `php/extras/markdown` | Parsedown, HTML To Markdown | MIT (the Parsedown file points to a license file that isn't included here) |
| `php/extras/webauthn` | WebAuthn | MIT |
| `php/extras/phpMQTT.php` | phpMQTT | MIT |
| `php/extras/simple_html_dom.php` | Simple HTML DOM | MIT |
| `php/extras/evalmath.class.php` | EvalMath | BSD |
| `php/extras/facebook` | Facebook client | BSD style |
| `php/extras/google` | Google API client | Apache 2.0 |
| `php/extras/databases/apache2buddy.pl` | apache2buddy | Apache 2.0 |
| `php/extras/phpexcel` | Excel reader | PHP License 3.0 |
| `wfiles/js/extras`, `wfiles/css/extras` | Bootstrap, Bulma, Chart.js, CodeMirror, jQuery, Materialize, UIkit, Quill, D3, C3, Pikaday and others | Mostly MIT or BSD; some Apache 2.0 (see each file) |

`annotator`, `html5_ie`, `impress` and similar files offer a choice of MIT or GPL. WaSQL uses them under MIT.

## Not yet confirmed

These have no clear license in the files, or a notice that needs checking.

| Path | What the files say |
| --- | --- |
| `wfiles/js/colorpicker.js` | Copyright 2011 David Durman, all rights reserved |
| `wfiles/css/extras/dropdown.css` | Copyright 2006-2008 Live Web Institute, all rights reserved |
| `php/extras/amazon` | A mix of notices, some Apache 2.0 and some BSD |
| `php/extras/git` | Copyright 2013 James Brumond |
| `php/extras/Mailchimp`, `php/extras/Mandrill`, `php/extras/fishbowl`, `php/extras/weather`, `php/extras/office365` | No clear license found |
| `wfiles/icons`, `wfiles/iconsets`, `wfiles/flags`, `wfiles/fonts` | Not checked |

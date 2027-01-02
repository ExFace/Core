# Setting up WAMP server on Windows

## Download and install

## Required configuration

### PHP extension `sodium`

TODO

### PHP extension `sqlsrv` if you plan to use Microsoft SQL Server for model DB

To install the model DB on SQL server your MUST enable the [sqlsrv PHP extension](https://github.com/microsoft/msphpsql/releases) before you start the installer! The extension MUST be enabled for the command line too.

1. Download the extension for your PHP version [here](https://github.com/microsoft/msphpsql/releases).
2. Copy the file `php_sqlsrv_74_ts.dll` (or any other version) to `wamp/bin/php/<version>/ext`
3. Add the following line to `wamp/bin/php/phpForApache.ini` **AND** `wamp/bin/php/phpForApache.ini` (the latter being used for CLI) somewhere among the other extensions: `extension=php_sqlsrv_74_ts.dll`
4. Restart all services in WAMP

## Recommended PHP settings

Use the following configuration in addition to the server-independent [recommendations](Recommended_PHP_settings.md).

## Disable directory listing for Apache icons

WAMP's Apache configuration exposes its built-in icons at `/icons/` and enables directory listing there by default. This alias points outside the application's document root, so the application's `.htaccess` does not control it.

1. Open `conf\extra\httpd-autoindex.conf` inside your active Apache folder, for example `C:\wamp\bin\apache\apache2.4.59`.
2. In the `<Directory "${SRVROOT}/icons">` block, change `Options Indexes MultiViews` to `Options MultiViews`.
3. Restart Apache using the WAMP tray menu.
4. Verify that `http://127.0.0.1/icons/` returns **403 Forbidden** instead of a directory listing. Individual icon files remain accessible.

## Installing additional PHP extensions

TODO

## Adding SSL certificates

1. Install [OpenSSL for Windows](https://slproweb.com/products/Win32OpenSSL.html)
2. Create a folder to work in (e.g. `c:\certs`)
3. Open a command prompt (`cmd`) as administrator and go to the created folder (`cd c:\certs`).
4. Create a private key via `openssl genrsa -out servername.2022.key 2048` \- where 2022 is the current year \(this has proven handy when renewing certificates later\)
5. Create a certificate request (CSR): create an empty text file named `req.conf` and add the contents below.
6. Ask your IT department create a `.crt` file from the `req.conf`. Rename the resulting `.crt` to something similar to the private key file - in our case that would be `servername.2022.key`
7. Put the files `servername.2022.key` and `servername.2022.crt` in a folder accessible for Apache - e.g. `c:\wamp\bin\Apache\apache2.4.52\conf\certs`.
8. Change the files `conf\httpd.conf` and `conf\extra\httpd-ssl.conf` inside your current Apache folder as shown in the chapters below

### CSR template

This file must be provided to the authority, that will issue the SSL certificate (probably your IT department). It is important to add all URL you will use to access your server as `DNS.x` entries

```
[req]
distinguished_name = req_distinguished_name
req_extensions = v3_req
prompt = no
[req_distinguished_name]
C = {country code - e.g. DE}
ST = {state code - e.g. BY}
L = {your city - e.g. Berlin}
O = {your company}
OU = {your business unit}
CN = {yourserver.yourdomain.com}
[v3_req]
keyUsage = keyEncipherment, dataEncipherment
extendedKeyUsage = serverAuth
subjectAltName = @alt_names
[alt_names]
DNS.1 = yourserver.yourdomain.com
DNS.2 = yourserver
```

### httpd.conf

Open `c:/wamp/bin/apache/apache2.x.xx/conf/httpd.conf`, find and un-comment (remove the #) the following 3 lines:

```
LoadModule ssl_module modules/mod_ssl.so
Include conf/extra/httpd-ssl.conf
LoadModule socache_shmcb_module modules/mod_socache_shmcb.so
```

### httpd-ssl.conf

Open `conf\extra\httpd-ssl.conf`, locate and edit the following lines (make sure to change the names of the certificates as required!). The file will contain a lot of other configuration, you will need to search for the lines below. The other configuration is optional.

You can also move the entire `<VirtualHost *:443>...</VirtualHost>` block to `conf/extra/httpd-vhosts.conf` to have all the virtual hosts in one place. The `httpd-vhosts.conf` is also accessible directly from the WAMP tray menu.

```
<VirtualHost *:443>
	ServerName localhost
    DocumentRoot "${INSTALL_DIR}/www"
    ServerAdmin {your email address}
	ErrorLog "${INSTALL_DIR}/logs/error.log"
	TransferLog "${INSTALL_DIR}/logs/access.log"
	SSLEngine on
	SSLOptions +FakeBasicAuth +ExportCertData +StrictRequire
	SSLCertificateFile      "${SRVROOT}/conf/key/yourserver.2022.crt"
	SSLCertificateKeyFile   "${SRVROOT}/conf/key/yourserver.2022.key"
#	SSLCACertificateFile    "${SRVROOT}/conf/Certs/Cacerts/Ca.crt"

	<Directory "${INSTALL_DIR}/www">
		Options -Indexes +Includes +FollowSymLinks -MultiViews
		AllowOverride all
		Require all granted
	</Directory>
	<FilesMatch "\.(cgi|shtml|phtml|php)$">
		SSLOptions +StdEnvVars
	</FilesMatch>

</VirtualHost>
```
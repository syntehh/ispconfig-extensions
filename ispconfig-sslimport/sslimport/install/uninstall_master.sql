-- ISPConfig extension "sslimport": remove the certificate store (certificates in websites stay)
DROP TABLE IF EXISTS `sslimport_assign`;
DROP TABLE IF EXISTS `sslimport_cert`;

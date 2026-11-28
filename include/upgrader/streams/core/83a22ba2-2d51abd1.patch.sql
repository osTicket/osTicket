/**
 * @version v1.17 security
 * @signature 2d51abd114454fb7eee062e2514e747b
 * @title Persist failed login attempt limits
 */

CREATE TABLE IF NOT EXISTS `%TABLE_PREFIX%auth_throttle` (
  `namespace` varchar(32) NOT NULL,
  `key` char(64) NOT NULL,
  `strikes` int(10) unsigned NOT NULL DEFAULT '0',
  `updated` datetime NOT NULL,
  PRIMARY KEY (`namespace`, `key`),
  KEY `updated` (`updated`)
) ENGINE=InnoDB DEFAULT CHARSET=ascii;

UPDATE `%TABLE_PREFIX%config`
    SET `value`='2d51abd114454fb7eee062e2514e747b', updated=NOW()
    WHERE `namespace`='core' AND `key`='schema_signature';

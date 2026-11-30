<?php

// Copyright (c) 2026 Paymos Labs
// SPDX-License-Identifier: GPL-2.0-or-later
// Licensed under the GNU General Public License version 2 or later. See LICENSE.

declare(strict_types=1);

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Installer\Installer;
use Joomla\Database\DatabaseInterface;

defined('_JEXEC') or die;

final class PlgHikashoppaymentPaymosInstallerScript
{
    private const NATIVE_TABLES = [
        'hikashop_order',
        'hikashop_history',
        'hikashop_product',
        'hikashop_order_product',
        'hikashop_discount',
        'hikashop_user',
    ];

    public function preflight($type, $parent): bool
    {
        if (!in_array($type, ['install', 'update', 'discover_install'], true)) {
            return true;
        }

        if (PHP_VERSION_ID < 80300 || !extension_loaded('curl') || !extension_loaded('openssl')) {
            return $this->reject('Paymos for HikaShop requires PHP 8.3 or later with cURL and OpenSSL.');
        }
        if (!self::isSupportedJoomlaVersion((string) JVERSION)) {
            return $this->reject('Paymos for HikaShop requires Joomla 5.x or 6.x.');
        }

        try {
            $manifest = Installer::parseXMLInstallFile(JPATH_ADMINISTRATOR . '/components/com_hikashop/hikashop.xml');
            $version = is_array($manifest) && is_string($manifest['version'] ?? null) ? $manifest['version'] : '';
            if (!ComponentHelper::isEnabled('com_hikashop') || !self::isSupportedHikaShopVersion($version)) {
                return $this->reject('Install and enable HikaShop 5.x or 6.x.');
            }

            $db = Factory::getContainer()->get(DatabaseInterface::class);
            if ($db->getServerType() !== 'mysql') {
                return $this->reject('Paymos for HikaShop requires MySQL or MariaDB with InnoDB.');
            }

            $tables = array_map(static fn (string $table): string => $db->getPrefix() . $table, self::NATIVE_TABLES);
            $quoted = array_map(static fn (string $table): string => $db->quote($table), $tables);
            $sql = 'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode(', ', $quoted) . ')';
            $engines = $db->setQuery($sql)->loadAssocList('TABLE_NAME', 'ENGINE');
            foreach ($tables as $table) {
                if (strcasecmp((string) ($engines[$table] ?? ''), 'InnoDB') !== 0) {
                    return $this->reject('Paymos for HikaShop requires InnoDB for HikaShop orders, order history, products, order items, discounts and users.');
                }
            }
        } catch (Throwable) {
            return $this->reject('Paymos for HikaShop could not verify the HikaShop installation and database tables.');
        }

        // Joomla copies the new files before postflight and ignores its false result. Migrate here, so an
        // update that cannot add required columns is refused while the previous version still runs.
        if ($type === 'update') {
            try {
                $db = Factory::getContainer()->get(DatabaseInterface::class);
                $migrated = self::ensureAttemptProductsColumn($db) && self::ensureRefundSeqColumn($db);
            } catch (Throwable) {
                $migrated = false;
            }
            if (!$migrated) {
                return $this->reject('Paymos for HikaShop could not update the payment attempt table.');
            }
        }

        return true;
    }

    public function postflight($type, $parent): bool
    {
        if (!in_array($type, ['install', 'update', 'discover_install'], true)) {
            return true;
        }

        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            if ($type === 'discover_install'
                || !self::tableExists($db, 'hikashop_paymos_attempt')
                || !self::tableExists($db, 'hikashop_paymos_refund')) {
                if (!self::executeInstallSql($db, __DIR__ . '/sql/install.mysql.utf8.sql')) {
                    return $this->reject('Paymos for HikaShop could not create its database tables.');
                }
            }
            if (!self::ensureAttemptProductsColumn($db) || !self::ensureRefundSeqColumn($db)) {
                return $this->reject('Paymos for HikaShop could not update the payment attempt table.');
            }
        } catch (Throwable) {
            return $this->reject('Paymos for HikaShop could not update the payment attempt table.');
        }

        return true;
    }

    public function uninstall($parent): bool
    {
        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $table = $db->quoteName('#__hikashop_payment');
            $db->setQuery("UPDATE $table SET payment_published = 0 WHERE payment_type = 'paymos'")->execute();
        } catch (Throwable) {
            // Best-effort cleanup so uninstalling never fails if HikaShop tables are already absent.
        }

        return true;
    }

    public static function isSupportedJoomlaVersion(string $version): bool
    {
        $trimmed = trim($version);
        return preg_match('/\A\d+\.\d+(?:\.\d+)?(?:[-+][0-9A-Za-z.-]+)?\z/', $trimmed) === 1
            && version_compare($trimmed, '5.0.0', '>=')
            && version_compare($trimmed, '7.0.0-dev', '<');
    }

    public static function isSupportedHikaShopVersion(string $version): bool
    {
        $trimmed = trim($version);
        return preg_match('/\A\d+\.\d+(?:\.\d+)?(?:[-+][0-9A-Za-z.-]+)?\z/', $trimmed) === 1
            && version_compare($trimmed, '5.0.0', '>=')
            && version_compare($trimmed, '7.0.0-dev', '<');
    }

    public static function tableExists(DatabaseInterface $db, string $tableWithoutPrefix): bool
    {
        $tableName = $db->getPrefix() . $tableWithoutPrefix;
        return (int) $db->setQuery(
            'SELECT COUNT(*) FROM information_schema.TABLES'
            . ' WHERE TABLE_SCHEMA = DATABASE()'
            . ' AND TABLE_NAME = ' . $db->quote($tableName)
        )->loadResult() > 0;
    }

    public static function executeInstallSql(DatabaseInterface $db, string $sqlPath): bool
    {
        if (!is_file($sqlPath)) {
            return false;
        }
        $sql = file_get_contents($sqlPath);
        if (!is_string($sql) || trim($sql) === '') {
            return false;
        }
        $queries = is_callable([$db, 'splitSql'])
            ? $db->splitSql($sql)
            : preg_split('/;\s*(?:\r?\n|\z)/', $sql);
        if (!is_array($queries)) {
            return false;
        }
        foreach ($queries as $query) {
            $trimmed = trim((string) $query);
            if ($trimmed === '') {
                continue;
            }
            if ($db->setQuery($trimmed)->execute() === false) {
                return false;
            }
        }

        return true;
    }

    public static function ensureAttemptProductsColumn(DatabaseInterface $db): bool
    {
        $tableName = $db->getPrefix() . 'hikashop_paymos_attempt';
        $exists = (int) $db->setQuery(
            'SELECT COUNT(*) FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE()'
            . ' AND TABLE_NAME = ' . $db->quote($tableName)
            . " AND COLUMN_NAME = 'products_json'"
        )->loadResult();
        if ($exists > 0) {
            return true;
        }

        $table = $db->quoteName('#__hikashop_paymos_attempt');
        $column = $db->quoteName('products_json');
        return $db->setQuery("ALTER TABLE $table ADD COLUMN $column LONGTEXT NULL")->execute() !== false;
    }

    public static function ensureRefundSeqColumn(DatabaseInterface $db): bool
    {
        $tableName = $db->getPrefix() . 'hikashop_paymos_refund';
        $exists = (int) $db->setQuery(
            'SELECT COUNT(*) FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE()'
            . ' AND TABLE_NAME = ' . $db->quote($tableName)
            . " AND COLUMN_NAME = 'seq'"
        )->loadResult();
        if ($exists > 0) {
            return true;
        }

        $table = $db->quoteName('#__hikashop_paymos_refund');
        $column = $db->quoteName('seq');
        return $db->setQuery(
            "ALTER TABLE $table ADD COLUMN $column BIGINT UNSIGNED NOT NULL AUTO_INCREMENT FIRST, ADD UNIQUE KEY $column ($column)"
        )->execute() !== false;
    }

    private function reject(string $message): bool
    {
        Factory::getApplication()->enqueueMessage($message, 'error');
        return false;
    }
}

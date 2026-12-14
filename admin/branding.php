<?php
// Read-only display settings shared by the public login and the admin layout.
require_once __DIR__ . '/../includes/xgp-brand.php';

function xgpAdminBrand(): array {
    static $brand = null;
    if ($brand !== null) return $brand;
    $values = [];
    try {
        $db = Database::getInstance();
        $rows = $db->fetchAll("SELECT name,value FROM " . $db->getTable('config')
            . " WHERE name IN ('site_title','name','sourceicon','copyright')");
        foreach ($rows as $row) {
            $values[$row['name']] = (string)($row['value'] ?? '');
        }
    } catch (Exception $e) {
        // A missing display setting must not prevent access to the login form.
    }
    $title = trim($values['site_title'] ?? '');
    if ($title === '') $title = trim($values['name'] ?? '');
    $brand = [
        'title' => $title !== '' ? $title : '软件源管理',
        'icon' => xgpBrandIconUrl($values['sourceicon'] ?? ''),
        'copyright' => trim($values['copyright'] ?? ''),
    ];
    return $brand;
}

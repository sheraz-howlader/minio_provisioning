<?php
/**
 * MinIo Provisioning - client area hooks.
 * Adds "Access Policy", "API Access" (API keys + quick connect) and "File Browser" under "Information".
 * Uses Lagom's tab pattern: href "#tabMzpPolicy" shows the pane with id "MzpPolicy".
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\View\Menu\Item as MenuItem;

add_hook('ClientAreaPrimarySidebar', 1, function (MenuItem $primarySidebar) {
    try {
        $panel = $primarySidebar->getChild('Service Details Overview');
        if (!$panel) {
            return;
        }
        $service = Menu::context('service');
        if (!$service || !$service->product || $service->product->module !== 'minio_provisioning') {
            return;
        }
        // Only show the extra tabs once the bucket exists (they need it).
        $linked = false;
        try {
            $linked = \WHMCS\Database\Capsule::table('mod_minio_provisioning')->where('service_id', (int)$service->id)->exists();
        } catch (\Throwable $e) {
        }
        if (!$linked) {
            return;
        }
        $info = $panel->getChild('Information');
        $order = $info ? (int)$info->getOrder() + 1 : 15;
        $panel->addChild('mzpAccessPolicy', [
            'label' => 'Access Policy',
            'uri' => '#tabMzpPolicy',
            'order' => $order,
            'icon' => 'fa-ticket ls ls-shield',
            'attributes' => ['dataToggleTab' => true],
        ]);
        $panel->addChild('mzpApiAccess', [
            'label' => 'API Access',
            'uri' => '#tabMzpApi',
            'order' => $order + 1,
            'icon' => 'fa-ticket ls ls-key',
            'attributes' => ['dataToggleTab' => true],
        ]);
        $panel->addChild('mzpFileBrowser', [
            'label' => 'File Browser',
            'uri' => '#tabMzpFiles',
            'order' => $order + 2,
            'icon' => 'fa-ticket ls ls-folder',
            'attributes' => ['dataToggleTab' => true],
        ]);
    } catch (\Throwable $e) {
        // never break the client area because of a sidebar item
    }
});

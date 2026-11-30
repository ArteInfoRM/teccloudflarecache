<?php
/**
 * Copyright 2026 Tecnoacquisti.com
 *
 * @author    Tecnoacquisti.com <helpdesk@tecnoacquisti.com>
 * @copyright 2026 Tecnoacquisti.com
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

/** Replaces generic invalidation hooks and preserves existing synchronization settings. */
function upgrade_module_1_1_0($module)
{
    if (!$module->registerCacheHooks()) {
        return false;
    }
    foreach (['actionClearCache', 'actionAdminPerformanceSave'] as $name) {
        $id = (int) Hook::getIdByName($name);
        if ($id && !$module->unregisterHook($id)) {
            return false;
        }
    }

    return true;
}

<?php
/**
 * Copyright 2026 Tecnoacquisti.com
 *
 * @author    Tecnoacquisti.com <helpdesk@tecnoacquisti.com>
 * @copyright 2026 Tecnoacquisti.com
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0
 * @version   1.2.0
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/src/CloudflareClient.php';

/**
 * Purges Cloudflare cache and manages safe cache bypass rules.
 */
class Teccloudflarecache extends Module
{
    private const CFG_TOKEN = 'TECCFC_TOKEN';
    private const CFG_ZONE_ID = 'TECCFC_ZONE_ID';
    private const CFG_ZONE_NAME = 'TECCFC_ZONE_NAME';
    private const CFG_SYNC_WITH_PS = 'TECCFC_SYNC_WITH_PS';
    private const CFG_RESOURCE_PURGE = 'TECCFC_RESOURCE_PURGE';
    private const CFG_BYPASS_ADMIN = 'TECCFC_BYPASS_ADMIN';
    private const CFG_BYPASS_URLS = 'TECCFC_BYPASS_URLS';
    private const CFG_MONITOR_URL = 'TECCFC_MONITOR_URL';
    private const CFG_LAST_STATUS = 'TECCFC_LAST_STATUS';
    private const TOKEN_MASK = '********';

    /**
     * Prevents duplicate purge calls during the current PHP request.
     *
     * @var bool
     */
    private static $purgeHandled = false;

    /** @var bool The native full clear has reached its Smarty step */
    private static $fullClearStarted = false;

    /** @var array<int, array<string, bool>> Distinct storefront URLs queued by shop */
    private $pendingUrls = [];

    /**
     * Initializes module metadata.
     */
    public function __construct()
    {
        $this->name = 'teccloudflarecache';
        $this->tab = 'administration';
        $this->version = '1.2.0';
        $this->author = 'Tecnoacquisti.com';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = [
            'min' => '1.7.0',
            'max' => '9.99.99',
        ];

        parent::__construct();

        $this->displayName = $this->l('Tec Cloudflare Cache');
        $this->description = $this->l('Purge and monitor Cloudflare cache from PrestaShop.');
        $this->confirmUninstall = $this->l('Uninstall Tec Cloudflare Cache?');
    }

    /**
     * Installs configuration defaults and available PrestaShop hooks.
     *
     * @return bool Whether installation completed successfully
     */
    public function install()
    {
        if (!parent::install()) {
            return false;
        }

        foreach ([
            self::CFG_TOKEN => '',
            self::CFG_ZONE_ID => '',
            self::CFG_ZONE_NAME => '',
            self::CFG_SYNC_WITH_PS => 0,
            self::CFG_RESOURCE_PURGE => 0,
            self::CFG_BYPASS_ADMIN => 0,
            self::CFG_BYPASS_URLS => '',
            self::CFG_MONITOR_URL => '',
            self::CFG_LAST_STATUS => '',
        ] as $key => $value) {
            if (!Configuration::updateValue($key, $value)) {
                return false;
            }
        }

        return $this->registerCacheHooks();
    }

    /** Registers the cache signals used on new installations and upgrades. */
    public function registerCacheHooks()
    {
        $hooks = [
            'actionClearCompileCache',
            'actionClearSf2Cache',
            'actionProductUpdate',
            'actionCategoryUpdate',
        ];
        if (class_exists('AdminPerformanceControllerCore')) {
            $hooks[] = 'actionAdminPerformanceControllerAfter';
        }

        return $this->registerHook($hooks);
    }

    /**
     * Deletes saved module configuration.
     *
     * @return bool Whether uninstallation completed successfully
     */
    public function uninstall()
    {
        foreach ([
            self::CFG_TOKEN,
            self::CFG_ZONE_ID,
            self::CFG_ZONE_NAME,
            self::CFG_SYNC_WITH_PS,
            self::CFG_RESOURCE_PURGE,
            self::CFG_BYPASS_ADMIN,
            self::CFG_BYPASS_URLS,
            self::CFG_MONITOR_URL,
            self::CFG_LAST_STATUS,
        ] as $key) {
            Configuration::deleteByName($key);
        }

        return parent::uninstall();
    }

    /** Detects the native full clear while the Smarty step is still on the stack. */
    public function hookActionClearCompileCache($params)
    {
        if (self::$purgeHandled) {
            return;
        }
        // The compile hook also fires on its own. Only these callers clear all caches.
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = isset($frame['class']) ? $frame['class'] : '';
            if (($frame['function'] === 'clearAllCache' && is_a($class, 'ToolsCore', true))
                || ($frame['function'] === 'clear' && $class === 'PrestaShop\\PrestaShop\\Core\\Cache\\Clearer\\CacheClearerChain')) {
                self::$fullClearStarted = true;

                return;
            }
        }
    }

    /** Completes synchronization when the full operation reaches the Symfony cache hook. */
    public function hookActionClearSf2Cache($params)
    {
        if (self::$fullClearStarted) {
            self::$fullClearStarted = false;
            $this->purgeAfterPrestaShopCacheClear();
        }
    }

    /** Handles the completed clear-cache action in the legacy Performance controller. */
    public function hookActionAdminPerformanceControllerAfter($params)
    {
        if (isset($params['controller']) && is_object($params['controller'])
            && is_a($params['controller'], 'AdminPerformanceControllerCore')
            && (string) Tools::getValue('empty_smarty_cache') === '1'
            && (string) Tools::getValue('empty_sf2_cache') === '1') {
            $this->purgeAfterPrestaShopCacheClear();
        }
    }

    /** Queues localized product URLs for a catalog update, including webservice writes. */
    public function hookActionProductUpdate($params)
    {
        $id = isset($params['id_product']) ? $params['id_product'] : null;
        if ((is_int($id) || is_string($id)) && Validate::isUnsignedId($id) && (int) $id > 0) {
            $this->queueResourceUrls('product', (int) $id);
        }
    }

    /** Queues localized category URLs after a category update. */
    public function hookActionCategoryUpdate($params)
    {
        if (isset($params['category']) && $params['category'] instanceof Category && Validate::isLoadedObject($params['category'])) {
            $this->queueResourceUrls('category', (int) $params['category']->id);
        }
    }

    /** Collects exact public links only for enabled shops associated with the resource. */
    private function queueResourceUrls($type, $id)
    {
        try {
            $associatedShops = null;
            foreach (Shop::getContextListShopID() as $idShop) {
                $idShop = (int) $idShop;
                $group = Shop::getGroupFromShop($idShop);
                if (!Configuration::get(self::CFG_RESOURCE_PURGE, null, $group, $idShop)) {
                    continue;
                }
                if ($associatedShops === null) {
                    $resource = $type === 'product' ? new Product($id) : new Category($id);
                    if (!Validate::isLoadedObject($resource)) {
                        return;
                    }
                    $associatedShops = array_map('intval', $resource->getAssociatedShops());
                }
                if (!in_array($idShop, $associatedShops, true)) {
                    continue;
                }
                $zone = (string) Configuration::get(self::CFG_ZONE_NAME, null, $group, $idShop);
                foreach (Language::getLanguages(true, $idShop, true) as $idLang) {
                    $url = $type === 'product'
                        ? $this->context->link->getProductLink($id, null, null, null, $idLang, $idShop)
                        : $this->context->link->getCategoryLink(new Category($id, $idLang, $idShop), null, $idLang, null, $idShop);
                    if (!$this->isResourceUrl($url, $zone)) {
                        continue;
                    }
                    if (!$this->pendingUrls) {
                        register_shutdown_function([$this, 'flushResourceUrls']);
                    }
                    $this->pendingUrls[$idShop][$url] = true;
                }
            }
        } catch (Throwable $exception) {
            $this->log('Could not resolve storefront URLs for a cache purge.', 2);
        }
    }

    /** Accepts exact HTTP storefront URLs within the configured zone. */
    private function isResourceUrl($url, $zone)
    {
        if (!is_string($url) || $zone === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f*\\\\]/', $url)) {
            return false;
        }
        $parts = parse_url($url);

        return isset($parts['scheme'], $parts['host'])
            && in_array($parts['scheme'], ['http', 'https'], true)
            && !array_intersect(['user', 'pass', 'port', 'fragment'], array_keys($parts))
            && filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && $this->isHostInZone(strtolower($parts['host']), strtolower($zone));
    }

    /** Sends unique URLs in bounded batches after catalog changes have completed. */
    public function flushResourceUrls()
    {
        foreach ($this->pendingUrls as $idShop => $urls) {
            $client = $this->getClient($idShop);
            foreach (array_chunk(array_keys($urls), 30) as $batch) {
                $result = $client->purgeFiles($batch);
                if (!$result['success']) {
                    $this->log('Cloudflare URL purge failed: ' . $result['message'], 2);
                    break;
                }
            }
        }
        $this->pendingUrls = [];
    }

    /**
     * Renders and processes the legacy configuration page for all supported versions.
     *
     * @return string Back-office HTML generated by PrestaShop HelperForm
     */
    public function getContent()
    {
        $output = '';

        if (Tools::isSubmit('tec_cf_save')) {
            $errors = $this->saveConfiguration();
            $output .= $this->formatErrors($errors);
            if (!$errors) {
                $output .= $this->displayConfirmation($this->l('Configuration saved.'));
            }
        }

        if (Tools::isSubmit('tec_cf_test')) {
            $result = $this->getClient()->verifyConnection();
            $output .= $result['success']
                ? $this->displayConfirmation($this->l('Cloudflare connection verified.'))
                : $this->displayError($this->l('Cloudflare connection failed: ') . $result['message']);
        }

        if (Tools::isSubmit('tec_cf_purge')) {
            $result = $this->purgeCloudflare('manual');
            $output .= $result['success']
                ? $this->displayConfirmation($this->l('Cloudflare cache purge requested.'))
                : $this->displayError($this->l('Cloudflare cache purge failed: ') . $result['message']);
        }

        if (Tools::isSubmit('tec_cf_monitor')) {
            $result = $this->testStorefrontCache();
            $output .= $result['success']
                ? $this->displayConfirmation($result['message'])
                : $this->displayError($result['message']);
        }

        if (Tools::isSubmit('tec_cf_apply_rules')) {
            $errors = $this->saveConfiguration();
            if ($errors) {
                $output .= $this->formatErrors($errors);
            } else {
                $result = $this->applyBypassRules();
                $output .= $result['success']
                    ? $this->displayConfirmation($this->l('Cloudflare bypass rules applied.'))
                    : $this->displayError($this->l('Cloudflare rules were not changed: ') . $result['message']);
            }
        }

        return $output . $this->renderConfigurationForm();
    }

    /**
     * Runs a non-blocking purge from cache-clear hooks.
     *
     * @return void
     */
    private function purgeAfterPrestaShopCacheClear()
    {
        if (self::$purgeHandled) {
            return;
        }

        self::$purgeHandled = true;
        try {
            $this->purgeCloudflare('prestashop-cache-clear');
        } catch (Throwable $exception) {
            $this->log('Could not resolve the cache purge scope.', 2);
        }
    }

    /**
     * Resolve active shops without changing the current back-office context.
     *
     * @return int[]
     */
    private function getPurgeShopIds()
    {
        $associations = Shop::getShopById((int) $this->id, 'id_module', 'module');

        return array_intersect(
            Shop::getContextListShopID(),
            Shop::getShops(true, null, true),
            array_column($associations ?: [], 'id_shop')
        );
    }

    /**
     * Share one result per zone while recording each participating shop separately.
     *
     * @param string $source Manual action or full PrestaShop cache clear
     *
     * @return array{success: bool, message: string}
     */
    private function purgeCloudflare($source)
    {
        $results = [];
        $failed = [];
        foreach ($this->getPurgeShopIds() as $idShop) {
            $idShop = (int) $idShop;
            try {
                $group = Shop::getGroupFromShop($idShop);
                if ($source !== 'manual' && !Configuration::get(self::CFG_SYNC_WITH_PS, null, $group, $idShop)) {
                    continue;
                }

                $zone = (string) Configuration::get(self::CFG_ZONE_ID, null, $group, $idShop);
                $token = (string) Configuration::get(self::CFG_TOKEN, null, $group, $idShop);
                if ($zone === '' && $token === '' && $source === 'manual') {
                    continue;
                }

                if (!preg_match('/^[a-f0-9]{32}$/D', $zone) || !preg_match('/^[A-Za-z0-9._~-]{20,300}$/D', $token)) {
                    $result = ['success' => false, 'message' => 'Missing or invalid zone credentials.'];
                } else {
                    if (!isset($results[$zone])) {
                        try {
                            $results[$zone] = $this->getClient($idShop)->purgeEverything();
                        } catch (Throwable $exception) {
                            $results[$zone] = ['success' => false, 'message' => 'Cloudflare request failed.'];
                        }
                    }
                    $result = $results[$zone];
                }

                $status = $source . ': ' . ($result['success'] ? 'success' : 'failed') . ' - ' . $result['message'];
                if (!Configuration::updateValue(self::CFG_LAST_STATUS, $status, false, $group, $idShop)) {
                    $this->log('Could not record purge status for shop ' . $idShop, 2);
                }
                $this->log('Shop ' . $idShop . ' purge ' . $status, $result['success'] ? 1 : 2);
                if (!$result['success']) {
                    $failed[] = $idShop;
                }
            } catch (Throwable $exception) {
                $failed[] = $idShop;
                $this->log('Could not process cache purge for shop ' . $idShop, 2);
            }
        }

        if ($failed) {
            return ['success' => false, 'message' => $this->l('Check the last status for shop IDs: ') . implode(', ', $failed)];
        }
        if (!$results) {
            return ['success' => false, 'message' => $this->l('API token or Zone ID is not configured.')];
        }

        return ['success' => true, 'message' => 'Cloudflare accepted the purge request.'];
    }

    /**
     * Checks the public storefront response for Cloudflare cache headers.
     *
     * @return array{success: bool, message: string}
     */
    private function testStorefrontCache()
    {
        if (!function_exists('curl_init')) {
            return ['success' => false, 'message' => $this->l('The PHP cURL extension is required.')];
        }

        $url = (string) Configuration::get(self::CFG_MONITOR_URL);
        if ($url === '') {
            $url = $this->context->link->getPageLink('index', true);
        }
        $handle = curl_init($url);
        if ($handle === false) {
            return ['success' => false, 'message' => $this->l('Unable to initialize the HTTP client.')];
        }

        curl_setopt_array($handle, [
            CURLOPT_NOBODY => true,
            CURLOPT_HEADER => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $headers = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($headers === false) {
            return ['success' => false, 'message' => $this->l('Storefront cache check failed: ') . $this->sanitizeDiagnostic($error)];
        }
        if (!preg_match('/^CF-Cache-Status:\s*([^\r\n]+)/im', $headers, $matches)) {
            return [
                'success' => true,
                'message' => $this->l('No Cloudflare cache status header was returned. Configure a public URL served through the selected Cloudflare zone to test cache status.'),
            ];
        }
        $cacheStatus = strtoupper(trim($matches[1]));
        $age = 'n/a';
        if (preg_match('/^Age:\s*(\d+)/im', $headers, $ageMatches)) {
            $age = $ageMatches[1] . ' seconds';
        }

        return [
            'success' => true,
            'message' => sprintf($this->l('Storefront HTTP %d. CF-Cache-Status: %s. Age: %s.'), $status, $cacheStatus, $age),
        ];
    }

    /**
     * Applies only module-owned bypass cache rules without altering other rules.
     *
     * @return array{success: bool, message: string}
     */
    private function applyBypassRules()
    {
        if (!$this->isCloudflareConfigured()) {
            return ['success' => false, 'message' => $this->l('API token or Zone ID is not configured.')];
        }

        if ((bool) Configuration::get(self::CFG_BYPASS_ADMIN) && !$this->isCurrentStoreInConfiguredZone()) {
            return [
                'success' => false,
                'message' => $this->l('The current PrestaShop host does not belong to the configured Cloudflare zone. Disable Back Office exclusion or configure this store for that zone.'),
            ];
        }

        $rules = $this->buildManagedRules();
        $client = $this->getClient();
        $existing = $client->getCacheRuleset();
        if (!$existing['success']) {
            return $existing;
        }

        $preservedRules = [];
        foreach ($existing['rules'] as $rule) {
            if (!isset($rule['description']) || strpos((string) $rule['description'], 'teccloudflarecache:') !== 0) {
                $preservedRules[] = $rule;
            }
        }

        if (count($preservedRules) + count($rules) > 10) {
            return [
                'success' => false,
                'message' => sprintf(
                    $this->l('The Free plan limit is 10 Cache Rules. Existing rules: %d. Requested module rules: %d.'),
                    count($preservedRules),
                    count($rules)
                ),
            ];
        }

        $result = $client->replaceCacheRules(
            array_merge($preservedRules, $rules),
            isset($existing['ruleset']) ? $existing['ruleset'] : []
        );
        if (!$result['success']) {
            $this->log('Cloudflare bypass rules failed: ' . $result['message'], 2);
        }

        return $result;
    }

    /**
     * Builds Cache Rules API payloads for configured safe exclusions.
     *
     * @return array<int, array<string, mixed>> Rules owned by this module
     */
    private function buildManagedRules()
    {
        $rules = [];
        if ((bool) Configuration::get(self::CFG_BYPASS_ADMIN)) {
            $adminDirectory = basename((string) _PS_ADMIN_DIR_);
            $storeUrl = $this->context->link->getBaseLink();
            $host = strtolower((string) parse_url($storeUrl, PHP_URL_HOST));
            $basePath = (string) parse_url($storeUrl, PHP_URL_PATH);
            $adminPath = rtrim($basePath, '/') . '/' . $adminDirectory;
            $rules[] = $this->buildBypassRule(
                'admin',
                '(http.host eq "' . $this->escapeExpressionString($host) . '" and (http.request.uri.path eq "'
                . $this->escapeExpressionString($adminPath) . '" or http.request.uri.path wildcard "'
                . $this->escapeExpressionString($adminPath) . '/*"))'
            );
        }

        foreach ($this->getConfiguredUrls() as $url) {
            $parts = parse_url($url);
            $host = strtolower((string) $parts['host']);
            $path = isset($parts['path']) ? (string) $parts['path'] : '/';
            $expression = '(http.host eq "' . $this->escapeExpressionString($host) . '" and http.request.uri.path wildcard "'
                . $this->escapeExpressionString($path) . '")';
            $rules[] = $this->buildBypassRule('url-' . sha1($url), $expression);
        }

        return $rules;
    }

    /**
     * Creates one Cloudflare bypass rule payload.
     *
     * @param string $identifier Stable module rule identifier
     * @param string $expression Cloudflare Rules language expression
     *
     * @return array<string, mixed> Rule payload
     */
    private function buildBypassRule($identifier, $expression)
    {
        return [
            'description' => 'teccloudflarecache:' . $identifier,
            'expression' => $expression,
            'action' => 'set_cache_settings',
            'action_parameters' => [
                'cache' => false,
            ],
            'enabled' => true,
        ];
    }

    /**
     * Saves validated configuration values and preserves a masked token.
     *
     * @return string[] Validation error messages
     */
    private function saveConfiguration()
    {
        $errors = [];
        $token = trim((string) Tools::getValue('TECCFC_TOKEN'));
        $zoneId = strtolower(trim((string) Tools::getValue('TECCFC_ZONE_ID')));
        $zoneName = strtolower(trim((string) Tools::getValue('TECCFC_ZONE_NAME')));
        $urls = trim((string) Tools::getValue('TECCFC_BYPASS_URLS'));
        $monitorUrl = trim((string) Tools::getValue('TECCFC_MONITOR_URL'));

        if ($token !== '' && strpos($token, self::TOKEN_MASK) === false && !preg_match('/^[A-Za-z0-9._~-]{20,300}$/', $token)) {
            $errors[] = $this->l('The API token format is invalid.');
        }
        if ($zoneId !== '' && !preg_match('/^[a-f0-9]{32}$/', $zoneId)) {
            $errors[] = $this->l('The Zone ID must contain 32 hexadecimal characters.');
        }
        if ($zoneName !== '' && !preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $zoneName)) {
            $errors[] = $this->l('The Zone name is invalid.');
        }

        foreach ([self::CFG_SYNC_WITH_PS, self::CFG_RESOURCE_PURGE] as $key) {
            if (!in_array(Tools::getValue($key, '0'), ['0', '1'], true)) {
                $errors[] = $this->l('Select a valid cache synchronization setting.');
            }
        }
        $validatedUrls = $this->validateBypassUrls($urls, $zoneName, $errors);
        $validatedMonitorUrl = $this->validateMonitorUrl($monitorUrl, $zoneName, $errors);
        if ($errors) {
            return $errors;
        }

        if ($token !== '' && strpos($token, self::TOKEN_MASK) === false) {
            Configuration::updateValue(self::CFG_TOKEN, $token);
        }
        Configuration::updateValue(self::CFG_ZONE_ID, $zoneId);
        Configuration::updateValue(self::CFG_ZONE_NAME, $zoneName);
        Configuration::updateValue(self::CFG_SYNC_WITH_PS, (int) (bool) Tools::getValue('TECCFC_SYNC_WITH_PS'));
        Configuration::updateValue(self::CFG_RESOURCE_PURGE, (int) Tools::getValue(self::CFG_RESOURCE_PURGE));
        Configuration::updateValue(self::CFG_BYPASS_ADMIN, (int) (bool) Tools::getValue('TECCFC_BYPASS_ADMIN'));
        Configuration::updateValue(self::CFG_BYPASS_URLS, implode("\n", $validatedUrls));
        Configuration::updateValue(self::CFG_MONITOR_URL, $validatedMonitorUrl);

        return [];
    }

    /**
     * Validates newline-separated full URLs and trailing path wildcards.
     *
     * @param string $value Submitted textarea content
     * @param string $zoneName Configured Cloudflare zone name
     * @param string[] $errors Validation errors appended by reference
     *
     * @return string[] Normalized and unique URLs
     */
    private function validateBypassUrls($value, $zoneName, &$errors)
    {
        $urls = [];
        foreach (preg_split('/\R/', $value) as $line) {
            $url = trim($line);
            if ($url === '') {
                continue;
            }
            if (strlen($url) > 2048 || preg_match('/[\x00-\x1F\x7F]/', $url)) {
                $errors[] = $this->l('Each bypass URL must be a safe URL no longer than 2048 characters.');
                continue;
            }
            if (substr_count($url, '*') > 1 || (strpos($url, '*') !== false && substr($url, -1) !== '*')) {
                $errors[] = sprintf($this->l('Invalid wildcard URL: %s'), $url);
                continue;
            }
            $normalizedForParsing = str_replace('*', 'placeholder', $url);
            $parts = parse_url($normalizedForParsing);
            if ($parts === false || !isset($parts['scheme'], $parts['host'])
                || !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
                || isset($parts['user'], $parts['pass'], $parts['port'], $parts['query'], $parts['fragment'])) {
                $errors[] = sprintf($this->l('Invalid bypass URL: %s'), $url);
                continue;
            }
            $host = strtolower((string) $parts['host']);
            if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host)
                || ($zoneName !== '' && !$this->isHostInZone($host, $zoneName))) {
                $errors[] = sprintf($this->l('The bypass URL host must belong to the configured zone: %s'), $url);
                continue;
            }
            $urls[] = $url;
        }

        return array_values(array_unique($urls));
    }

    /**
     * Determines whether a hostname is the selected zone or one of its subdomains.
     *
     * @param string $host Submitted hostname
     * @param string $zoneName Selected zone hostname
     *
     * @return bool Whether the hostname belongs to the zone
     */
    private function isHostInZone($host, $zoneName)
    {
        return $host === $zoneName || substr($host, -strlen('.' . $zoneName)) === '.' . $zoneName;
    }

    /**
     * Validates a public URL used only to inspect Cloudflare cache headers.
     *
     * @param string $url Submitted monitor URL
     * @param string $zoneName Configured Cloudflare zone name
     * @param string[] $errors Validation errors appended by reference
     *
     * @return string Normalized monitor URL or an empty string
     */
    private function validateMonitorUrl($url, $zoneName, &$errors)
    {
        if ($url === '') {
            return '';
        }
        if (strlen($url) > 2048 || strpos($url, '*') !== false || preg_match('/[\x00-\x1F\x7F]/', $url)) {
            $errors[] = $this->l('The cache status URL is invalid.');

            return '';
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
            || isset($parts['user'], $parts['pass'], $parts['port'], $parts['fragment'])) {
            $errors[] = $this->l('The cache status URL must be an absolute HTTP or HTTPS URL without credentials or a port.');

            return '';
        }
        $host = strtolower((string) $parts['host']);
        if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host)
            || ($zoneName !== '' && !$this->isHostInZone($host, $zoneName))) {
            $errors[] = $this->l('The cache status URL host must belong to the configured zone.');

            return '';
        }

        return $url;
    }

    /**
     * Checks whether the current shop hostname belongs to the selected zone.
     *
     * @return bool Whether the Back Office exclusion can safely be applied
     */
    private function isCurrentStoreInConfiguredZone()
    {
        $zoneName = (string) Configuration::get(self::CFG_ZONE_NAME);
        $storeUrl = $this->context->link->getBaseLink();
        $host = parse_url($storeUrl, PHP_URL_HOST);

        return $zoneName !== '' && is_string($host) && $this->isHostInZone(strtolower($host), strtolower($zoneName));
    }

    /**
     * Returns normalized bypass URLs stored in configuration.
     *
     * @return string[] URL patterns
     */
    private function getConfiguredUrls()
    {
        return array_values(array_filter(preg_split('/\R/', (string) Configuration::get(self::CFG_BYPASS_URLS))));
    }

    /**
     * Escapes a literal for a Cloudflare Rules language string expression.
     *
     * @param string $value Untrusted literal value
     *
     * @return string Escaped literal
     */
    private function escapeExpressionString($value)
    {
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    }

    /**
     * Renders module settings using PrestaShop's cross-version form helper.
     *
     * @return string Back-office form HTML
     */
    private function renderConfigurationForm()
    {
        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->identifier = $this->identifier;
        $helper->submit_action = 'tec_cf_save';
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->fields_value = $this->getFormValues();

        return $helper->generateForm([
            $this->buildConnectionForm(),
            $this->buildSynchronizationForm(),
            $this->buildRulesForm(),
            $this->buildPurgeForm(),
        ]);
    }

    /**
     * Returns connection form settings.
     *
     * @return array<string, mixed> HelperForm definition
     */
    private function buildConnectionForm()
    {
        return [
            'form' => [
                'legend' => ['title' => $this->l('Cloudflare connection'), 'icon' => 'icon-cloud'],
                'input' => [
                    ['type' => 'text', 'label' => $this->l('API Token'), 'name' => 'TECCFC_TOKEN', 'required' => false, 'desc' => $this->l('Use a scoped Cloudflare API Token. The saved value is masked.')],
                    ['type' => 'text', 'label' => $this->l('Zone ID'), 'name' => 'TECCFC_ZONE_ID', 'maxlength' => 32, 'required' => false],
                    ['type' => 'text', 'label' => $this->l('Zone name'), 'name' => 'TECCFC_ZONE_NAME', 'maxlength' => 253, 'required' => false, 'desc' => $this->l('Example: example.com. It validates the bypass URL host names.')],
                    ['type' => 'text', 'label' => $this->l('Cache status URL'), 'name' => 'TECCFC_MONITOR_URL', 'maxlength' => 2048, 'required' => false, 'desc' => $this->l('Optional public URL in the selected Cloudflare zone used by Test storefront cache. Leave empty to check the current PrestaShop storefront.')],
                ],
                'submit' => ['title' => $this->l('Save'), 'name' => 'tec_cf_save'],
                'buttons' => [['title' => $this->l('Test connection'), 'name' => 'tec_cf_test', 'type' => 'submit', 'icon' => 'process-icon-refresh']],
            ],
        ];
    }

    /**
     * Returns PrestaShop cache synchronization settings.
     *
     * @return array<string, mixed> HelperForm definition
     */
    private function buildSynchronizationForm()
    {
        return [
            'form' => [
                'legend' => ['title' => $this->l('PrestaShop cache synchronization'), 'icon' => 'icon-refresh'],
                'input' => [[
                    'type' => 'switch',
                    'label' => $this->l('Purge the Cloudflare zone on a full PrestaShop cache clear'),
                    'name' => 'TECCFC_SYNC_WITH_PS',
                    'is_bool' => true,
                    'values' => [['id' => 'sync_on', 'value' => 1, 'label' => $this->l('Enabled')], ['id' => 'sync_off', 'value' => 0, 'label' => $this->l('Disabled')]],
                ], [
                    'type' => 'switch',
                    'label' => $this->l('Purge product and category URLs after updates'),
                    'name' => self::CFG_RESOURCE_PURGE,
                    'is_bool' => true,
                    'values' => [['id' => 'resource_on', 'value' => 1, 'label' => $this->l('Enabled')], ['id' => 'resource_off', 'value' => 0, 'label' => $this->l('Disabled')]],
                    'desc' => $this->l('Send the current page URL for each active shop language.'),
                ]],
                'submit' => ['title' => $this->l('Save'), 'name' => 'tec_cf_save'],
            ],
        ];
    }

    /**
     * Returns cache bypass rule settings.
     *
     * @return array<string, mixed> HelperForm definition
     */
    private function buildRulesForm()
    {
        return [
            'form' => [
                'legend' => ['title' => $this->l('Rule Manager'), 'icon' => 'icon-shield'],
                'input' => [
                    ['type' => 'switch', 'label' => $this->l('Exclude PrestaShop Back Office'), 'name' => 'TECCFC_BYPASS_ADMIN', 'is_bool' => true, 'values' => [['id' => 'admin_on', 'value' => 1, 'label' => $this->l('Enabled')], ['id' => 'admin_off', 'value' => 0, 'label' => $this->l('Disabled')]]],
                    ['type' => 'textarea', 'label' => $this->l('Bypass URLs'), 'name' => 'TECCFC_BYPASS_URLS', 'cols' => 70, 'rows' => 8, 'desc' => $this->l('One absolute HTTP or HTTPS URL per line. A wildcard is allowed only at the end of the path, for example https://www.example.com/mag/*.')],
                ],
                'submit' => ['title' => $this->l('Save'), 'name' => 'tec_cf_save'],
                'buttons' => [['title' => $this->l('Apply bypass rules'), 'name' => 'tec_cf_apply_rules', 'type' => 'submit', 'icon' => 'process-icon-save']],
            ],
        ];
    }

    /**
     * Returns the manual cache purge form.
     *
     * @return array<string, mixed> HelperForm definition
     */
    private function buildPurgeForm()
    {
        return [
            'form' => [
                'legend' => ['title' => $this->l('Cache purge'), 'icon' => 'icon-trash'],
                'description' => Shop::isFeatureActive() && Shop::getContext() !== Shop::CONTEXT_SHOP
                    ? $this->l('Purge everything clears all configured zones in the selected shops, even when automatic synchronization is off. Select a single shop to see its last status.')
                    : $this->l('Last status: ') . ((string) Configuration::get(self::CFG_LAST_STATUS) ?: $this->l('No Cloudflare operation has been recorded.')),
                'submit' => ['title' => $this->l('Purge everything'), 'name' => 'tec_cf_purge', 'class' => 'btn btn-warning'],
                'buttons' => [['title' => $this->l('Test storefront cache'), 'name' => 'tec_cf_monitor', 'type' => 'submit', 'icon' => 'process-icon-refresh']],
            ],
        ];
    }

    /**
     * Returns form values while masking the stored API token.
     *
     * @return array<string, mixed> Form values
     */
    private function getFormValues()
    {
        $token = (string) Configuration::get(self::CFG_TOKEN);

        return [
            'TECCFC_TOKEN' => $token === '' ? '' : self::TOKEN_MASK . substr($token, -4),
            'TECCFC_ZONE_ID' => (string) Configuration::get(self::CFG_ZONE_ID),
            'TECCFC_ZONE_NAME' => (string) Configuration::get(self::CFG_ZONE_NAME),
            self::CFG_RESOURCE_PURGE => (int) Configuration::get(self::CFG_RESOURCE_PURGE),
            'TECCFC_SYNC_WITH_PS' => (int) Configuration::get(self::CFG_SYNC_WITH_PS),
            'TECCFC_BYPASS_ADMIN' => (int) Configuration::get(self::CFG_BYPASS_ADMIN),
            'TECCFC_BYPASS_URLS' => (string) Configuration::get(self::CFG_BYPASS_URLS),
            'TECCFC_MONITOR_URL' => (string) Configuration::get(self::CFG_MONITOR_URL),
        ];
    }

    /**
     * Creates an API client from validated stored configuration.
     *
     * @return TecCloudflareCacheClient API client
     */
    protected function getClient($idShop = null)
    {
        $group = $idShop === null ? null : Shop::getGroupFromShop($idShop);

        return new TecCloudflareCacheClient(
            (string) Configuration::get(self::CFG_TOKEN, null, $group, $idShop),
            (string) Configuration::get(self::CFG_ZONE_ID, null, $group, $idShop)
        );
    }

    /**
     * Checks whether a Cloudflare API call can be attempted.
     *
     * @return bool Whether credentials are present
     */
    private function isCloudflareConfigured()
    {
        return (string) Configuration::get(self::CFG_TOKEN) !== '' && (string) Configuration::get(self::CFG_ZONE_ID) !== '';
    }

    /**
     * Displays all validation errors using PrestaShop's admin UI.
     *
     * @param string[] $errors Error messages
     *
     * @return string Rendered error markup
     */
    private function formatErrors($errors)
    {
        $output = '';
        foreach ($errors as $error) {
            $output .= $this->displayError($error);
        }

        return $output;
    }

    /**
     * Adds a redacted operation message to PrestaShop logs.
     *
     * @param string $message Safe diagnostic message
     * @param int $severity PrestaShop log severity
     *
     * @return void
     */
    private function log($message, $severity)
    {
        PrestaShopLogger::addLog('Tec Cloudflare Cache: ' . substr($message, 0, 500), $severity, null, 'Teccloudflarecache', (int) $this->id, true);
    }

    /**
     * Removes control characters from a transport diagnostic.
     *
     * @param string $message Raw transport error
     *
     * @return string Safe diagnostic message
     */
    private function sanitizeDiagnostic($message)
    {
        return preg_replace('/[^A-Za-z0-9 .,:;()_-]/', '', substr($message, 0, 180));
    }
}

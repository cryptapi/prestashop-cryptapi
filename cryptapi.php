<?php
/**
 * 2022 CryptAPI
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to info@cryptapi.io so we can send you a copy immediately.
 *
 * @author CryptAPI <info@cryptapi.io>
 * @copyright  2022 CryptAPI
 * @license    http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once 'lib/CryptAPIHelper.php';

class cryptapi extends PaymentModule
{
    protected $_html = '';

    public $details;
    public $owner;
    public $address;
    public $extra_mail_vars;

    public const CRYPTAPI_WAITING = 'CRYPTAPI_WAITING';
    public const VERIFY_DOMAIN_URL = 'https://cryptapi.io/verify_domain/';
    public const VERIFY_DOMAIN_GUIDE_URL = 'https://docs.cryptapi.io/kb/developers/how-to-verify-your-callback-domain';

    public function __construct()
    {
        $this->name = 'cryptapi';
        $this->tab = 'payments_gateways';
        $this->version = '2.0.2';
        $this->ps_versions_compliancy = ['min' => '1.7', 'max' => '9.99.99'];
        $this->author = 'CryptAPI';
        $this->controllers = ['state', 'validation', 'callback', 'success', 'cronjob', 'fee'];
        $this->currencies = true;
        $this->currencies_mode = 'checkbox';
        $this->bootstrap = true;
        $this->module_key = 'a410c2de952f0ad1dc7c5225f1d69ffd';

        parent::__construct();

        $this->displayName = $this->l('CryptAPI – Crypto Payment Gateway for PrestaShop', '', 'en');
        $this->description = $this->l('Accept cryptocurrency payments on your PrestaShop website', '', 'en');
        $this->confirmUninstall = $this->l('Are you sure you want to uninstall?', '', 'en');

        if (!count(Currency::checkPaymentCurrencies($this->id))) {
            $this->warning = $this->l('No currency has been set for this module.', '', 'en');
        }
    }

    public function install()
    {
        $db = Db::getInstance();
        if (
            !parent::install() ||
            !$this->registerHook('paymentOptions') ||
            !$this->registerHook('paymentReturn') ||
            !$this->registerHook('displayAdminOrderTabOrder') ||
            !$this->registerHook('displayAdminOrderTabContent') ||
            !$this->registerHook('displayAdminOrderTabLink')
        ) {
            return false;
        }

        if (!$this->addOrderState()) {
            return false;
        }

        if (!$db->Execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'cryptapi_order`(
            `order_id` INT NOT NULL,
            `response` TEXT,
            PRIMARY KEY (`order_id`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4')) {
            return false;
        }

        if (!$db->Execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'cryptapi_coins`(
            `id` INT NOT NULL PRIMARY KEY,
            `coins` TEXT
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4')) {
            return false;
        }

        // No service fee until the merchant picks one. A reinstall keeps the
        // merchant's earlier choice.
        if (!Configuration::hasKey('cryptapi_fee_order_percentage')) {
            Configuration::updateValue('cryptapi_fee_order_percentage', '0');
        }

        return true;
    }

    public function uninstall()
    {
        Configuration::deleteByName('cryptapi_pubkey');
        Configuration::deleteByName('cryptapi_pubkey_fetched_at');

        return parent::uninstall()
            && $this->unregisterHook('paymentOptions')
            && $this->unregisterHook('paymentReturn')
            && $this->unregisterHook('displayAdminOrderTabOrder')
            && $this->unregisterHook('displayAdminOrderTabLink')
            && $this->unregisterHook('displayAdminOrderTabContent')
            && Configuration::updateValue('cryptapi_active', 0);
    }

    public function getContent()
    {
        $output = '';

        // Only the domain notice's hide button posts this.
        if (Tools::isSubmit('submitCryptapiHideDomainNotice')) {
            Configuration::updateValue('cryptapi_domain_verified', 1);
        }

        if (Tools::isSubmit('submit' . $this->name)) {
            $db = Db::getInstance();
            $save_coins = [];

            $active = (string) Tools::getValue('cryptapi_active');
            $title = (string) Tools::getValue('cryptapi_checkout_title');
            $api_key = (string) Tools::getValue('cryptapi_api_key');
            $show_branding = (string) Tools::getValue('cryptapi_show_branding');
            $add_blockchain_fee = (string) Tools::getValue('cryptapi_add_blockchain_fee');
            $fee_order_percentage = (string) Tools::getValue('cryptapi_fee_order_percentage');
            $qrcode_setting = (string) Tools::getValue('cryptapi_qrcode_setting');
            $color_scheme = (string) Tools::getValue('cryptapi_color_scheme');
            $disable_conversion = (string) Tools::getValue('cryptapi_disable_conversion');
            $qrcode_size = (string) Tools::getValue('cryptapi_qrcode_size');
            $coins_cache = (string) Tools::getValue('cryptapi_coins_cache');
            $refresh_value_interval = (string) Tools::getValue('cryptapi_refresh_value_interval');
            $order_cancelation_timeout = (string) Tools::getValue('cryptapi_order_cancelation_timeout');
            $cronjob_nonce = Tools::getValue('cryptapi_cronjob_nonce');
            $coins = Tools::getValue('cryptapi_coins');

            // Validation — on any failure show the error AND re-render the form so
            // the merchant keeps their input and can correct it (never a bare error
            // page with no form).
            if (empty($title) || !Validate::isString($title)) {
                return $this->displayError($this->l('Please enter a valid checkout title.', '', 'en')) . $this->displayForm();
            }

            if (empty($coins_cache) || !Validate::isString($coins_cache)) {
                return $this->displayError($this->l('Could not read the cryptocurrency list (it came back empty). Reload the settings page and try again — if it persists, the CryptAPI API may be unreachable.', '', 'en')) . $this->displayForm();
            }

            if (empty($qrcode_size) || !Validate::isInt($qrcode_size)) {
                return $this->displayError($this->l('Invalid Configuration value. Qr Code Size must be a number.', '', 'en')) . $this->displayForm();
            }

            if (empty($coins)) {
                return $this->displayError($this->l('Invalid Configuration value. Please select the cryptocurrencies you want to enable.', '', 'en')) . $this->displayForm();
            }

            if (!in_array($color_scheme, ['light', 'dark', 'auto'], true)) {
                return $this->displayError($this->l('Please choose a valid color scheme (light, dark or auto).', '', 'en')) . $this->displayForm();
            }

            foreach ($coins as $selected_coin) {
                $save_coins[] = $selected_coin;
            }

            $decoded_coins_cache = json_decode($coins_cache, true);
            if (!is_array($decoded_coins_cache)) {
                return $this->displayError($this->l('The cryptocurrency list could not be parsed. Reload the settings page and try again.', '', 'en')) . $this->displayForm();
            }

            // Validate tickers/names/addresses first and collect the address writes,
            // so nothing is persisted until every submitted value is known valid.
            $addressesToSave = [];
            foreach ($decoded_coins_cache as $ticker => $coin) {
                // Whitelist the ticker/name values before they are cached and later
                // rendered in the checkout form. Tickers are alphanumeric plus _ . -
                // (real CryptAPI tickers include dots for bridged tokens, e.g.
                // arbitrum_usdc.e); the name must be a safe generic display name.
                // This still blocks HTML/JS (< > " ' & / space …) while accepting
                // every legitimate coin.
                if (!preg_match('/^[a-zA-Z0-9_.-]+$/', (string) $ticker) || !Validate::isGenericName((string) $coin)) {
                    return $this->displayError(
                        sprintf($this->l('Rejected cryptocurrency entry "%1$s" => "%2$s" (unexpected characters). Reload the settings page and try again.', '', 'en'), (string) $ticker, (string) $coin)
                    ) . $this->displayForm();
                }

                $configKey = cryptapi::coinAddressConfigKey($ticker);
                $cryptocurrency_value = trim((string) Tools::getValue($configKey));

                if (!cryptapi::validateCryptoAddress($ticker, $cryptocurrency_value)) {
                    return $this->displayError(
                        sprintf($this->l('Invalid %s address: please double-check the wallet address before saving.', '', 'en'), strtoupper($ticker))
                    ) . $this->displayForm();
                }

                $addressesToSave[$configKey] = $cryptocurrency_value;
            }

            // Persist everything. Each write is checked and the whole block is
            // guarded so a DB failure surfaces as a clear admin error (plus a log
            // entry) instead of a fatal PrestaShopDatabaseException (dev mode) or a
            // false "Settings updated" (prod, where failed writes return false).
            try {
                $ok = true;

                foreach ($addressesToSave as $configKey => $address) {
                    $ok = Configuration::updateValue($configKey, $address) && $ok;
                }

                // Update the selected-currencies row; create it if it doesn't exist.
                if (empty($db->getRow('SELECT id FROM `' . _DB_PREFIX_ . 'cryptapi_coins` WHERE id=1'))) {
                    $ok = $db->insert('cryptapi_coins', [
                        'id' => 1,
                        'coins' => json_encode($save_coins),
                    ]) && $ok;
                } else {
                    $ok = $db->update('cryptapi_coins', [
                        'coins' => json_encode($save_coins),
                    ], 'id=1') && $ok;
                }

                $ok = Configuration::updateValue('cryptapi_active', $active) && $ok;
                $ok = Configuration::updateValue('cryptapi_checkout_title', $title) && $ok;
                $ok = Configuration::updateValue('cryptapi_api_key', $api_key) && $ok;
                $ok = Configuration::updateValue('cryptapi_add_blockchain_fee', $add_blockchain_fee) && $ok;
                $ok = Configuration::updateValue('cryptapi_fee_order_percentage', $fee_order_percentage) && $ok;
                $ok = Configuration::updateValue('cryptapi_show_branding', $show_branding) && $ok;
                $ok = Configuration::updateValue('cryptapi_qrcode_setting', $qrcode_setting) && $ok;
                $ok = Configuration::updateValue('cryptapi_color_scheme', $color_scheme) && $ok;
                $ok = Configuration::updateValue('cryptapi_qrcode_size', $qrcode_size) && $ok;
                $ok = Configuration::updateValue('cryptapi_refresh_value_interval', $refresh_value_interval) && $ok;
                $ok = Configuration::updateValue('cryptapi_order_cancelation_timeout', $order_cancelation_timeout) && $ok;
                $ok = Configuration::updateValue('cryptapi_disable_conversion', $disable_conversion) && $ok;
                $ok = Configuration::updateValue('cryptapi_coins_cache', $coins_cache) && $ok;
                $ok = Configuration::updateValue('cryptapi_cronjob_nonce', $cronjob_nonce) && $ok;

                if (!$ok) {
                    throw new PrestaShopException('One or more settings could not be written to the database.');
                }

                $output = $this->displayConfirmation($this->l('Settings updated', '', 'en'));
            } catch (Exception $e) {
                PrestaShopLogger::addLog('CryptAPI: settings save failed — ' . $e->getMessage(), 3);
                $output = $this->displayError(
                    $this->l('Could not save your settings. Please try again; if the problem persists, check Advanced Parameters → Logs for details.', '', 'en')
                );
            }
        }

        // display any message, then the form
        return $output . $this->displayForm();
    }

    public function displayForm()
    {
        $db = Db::getInstance();

        // Null when the API can't be reached. Keep the null for the hidden
        // coins_cache field (the save refuses it) and loop over $coin_list.
        $cryptocurrencies_api = CryptAPIHelper::get_supported_coins();
        $coin_list = $cryptocurrencies_api ?: [];
        $cryptocurrencies = [];

        foreach ($coin_list as $ticker => $coin) {
            $cryptocurrencies[] = [
                'id_option' => $ticker,
                'name' => $coin,
            ];
        }

        $default_nonce = empty(Tools::getValue('cryptapi_cronjob_nonce', Configuration::get('cryptapi_cronjob_nonce'))) ? cryptapi::generateNonce() : Tools::getValue('cryptapi_cronjob_nonce', Configuration::get('cryptapi_cronjob_nonce'));

        $form = [
            'form' => [
                'legend' => [
                    'title' => $this->l('Settings', '', 'en'),
                ],
                'input' => [
                    [
                        'type' => 'select',
                        'label' => $this->l('Activate:', '', 'en'),
                        'desc' => $this->l('This enables CryptAPI Payment Gateway', '', 'en'),
                        'name' => 'cryptapi_active',
                        'required' => true,
                        'options' => [
                            'query' => [
                                [
                                    'id_option' => 1,
                                    'name' => $this->trans('Yes', [], 'Admin.Global'),
                                ],
                                [
                                    'id_option' => 0,
                                    'name' => $this->trans('No', [], 'Admin.Global'),
                                ],
                            ],
                            'id' => 'id_option',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Title', '', 'en'),
                        'name' => 'cryptapi_checkout_title',
                        'size' => 20,
                        'required' => true,
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Add the blockchain fee to the order:', '', 'en'),
                        'desc' => $this->l('This will add an estimation of the blockchain fee to the order value', '', 'en'),
                        'name' => 'cryptapi_add_blockchain_fee',
                        'options' => [
                            'query' => [
                                [
                                    'id_option' => 1,
                                    'name' => $this->trans('Yes', [], 'Admin.Global'),
                                ],
                                [
                                    'id_option' => 0,
                                    'name' => $this->trans('No', [], 'Admin.Global'),
                                ],
                            ],
                            'id' => 'id_option',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Service fee manager:', '', 'en'),
                        'name' => 'cryptapi_fee_order_percentage',
                        'options' => [
                            // 0% comes first: a browser shows the first
                            // option when the saved value matches none.
                            'query' => [
                                [
                                    'id_option' => '0',
                                    'name' => '0%',
                                ],
                                [
                                    'id_option' => '0.05',
                                    'name' => '5%',
                                ],
                                [
                                    'id_option' => '0.048',
                                    'name' => '4.8%',
                                ],
                                [
                                    'id_option' => '0.045',
                                    'name' => '4.5%',
                                ],
                                [
                                    'id_option' => '0.045',
                                    'name' => '4.5%',
                                ],
                                [
                                    'id_option' => '0.042',
                                    'name' => '4.2%',
                                ],
                                [
                                    'id_option' => '0.04',
                                    'name' => '4%',
                                ],
                                [
                                    'id_option' => '0.038',
                                    'name' => '3.8%',
                                ],
                                [
                                    'id_option' => '0.035',
                                    'name' => '3.5%',
                                ],
                                [
                                    'id_option' => '0.032',
                                    'name' => '3.2%',
                                ],
                                [
                                    'id_option' => '0.03',
                                    'name' => '3%',
                                ],
                                [
                                    'id_option' => '0.028',
                                    'name' => '2.8%',
                                ],
                                [
                                    'id_option' => '0.025',
                                    'name' => '2.5%',
                                ],
                                [
                                    'id_option' => '0.022',
                                    'name' => '2.2%',
                                ],
                                [
                                    'id_option' => '0.02',
                                    'name' => '2%',
                                ],
                                [
                                    'id_option' => '0.018',
                                    'name' => '1.8%',
                                ],
                                [
                                    'id_option' => '0.015',
                                    'name' => '1.5%',
                                ],
                                [
                                    'id_option' => '0.012',
                                    'name' => '1.2%',
                                ],
                                [
                                    'id_option' => '0.01',
                                    'name' => '1%',
                                ],
                                [
                                    'id_option' => '0.0090',
                                    'name' => '0.90%',
                                ],
                                [
                                    'id_option' => '0.0085',
                                    'name' => '0.85%',
                                ],
                                [
                                    'id_option' => '0.0080',
                                    'name' => '0.80%',
                                ],
                                [
                                    'id_option' => '0.0075',
                                    'name' => '0.75%',
                                ],
                                [
                                    'id_option' => '0.0070',
                                    'name' => '0.70%',
                                ],
                                [
                                    'id_option' => '0.0065',
                                    'name' => '0.65%',
                                ],
                                [
                                    'id_option' => '0.0060',
                                    'name' => '0.60%',
                                ],
                                [
                                    'id_option' => '0.0055',
                                    'name' => '0.55%',
                                ],
                                [
                                    'id_option' => '0.0050',
                                    'name' => '0.50%',
                                ],
                                [
                                    'id_option' => '0.0040',
                                    'name' => '0.40%',
                                ],
                                [
                                    'id_option' => '0.0030',
                                    'name' => '0.30%',
                                ],
                                [
                                    'id_option' => '0.0025',
                                    'name' => '0.25%',
                                ],
                            ],
                            'id' => 'id_option',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Show CryptAPI branding:', '', 'en'),
                        'desc' => $this->l('Show CryptAPI logo and credits below the QR code', '', 'en'),
                        'name' => 'cryptapi_show_branding',
                        'options' => [
                            'query' => [
                                [
                                    'id_option' => 1,
                                    'name' => $this->trans('Yes', [], 'Admin.Global'),
                                ],
                                [
                                    'id_option' => 0,
                                    'name' => $this->trans('No', [], 'Admin.Global'),
                                ],
                            ],
                            'id' => 'id_option',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('QR Code to show:', '', 'en'),
                        'name' => 'cryptapi_qrcode_setting',
                        'options' => [
                            'query' => [
                                [
                                    'id_option' => 'without_amount',
                                    'name' => 'Default Without Amount',
                                ],
                                [
                                    'id_option' => 'amount',
                                    'name' => 'Default Amount',
                                ],
                                [
                                    'id_option' => 'hide_without_amount',
                                    'name' => 'Hide Without Amount',
                                ],
                                [
                                    'id_option' => 'hide_amount',
                                    'name' => 'Hide Amount',
                                ],
                            ],
                            'id' => 'id_option',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('QR Code size', '', 'en'),
                        'name' => 'cryptapi_qrcode_size',
                        'required' => true,
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Color Scheme:', '', 'en'),
                        'desc' => $this->l('Selects the color scheme of the plugin to match your website (Light, Dark and Auto to automatically detect it)', '', 'en'),
                        'required' => true,
                        'name' => 'cryptapi_color_scheme',
                        'options' => [
                            'query' => [
                                [
                                    'id_option' => 'light',
                                    'name' => $this->l('Light', '', 'en'),
                                ],
                                [
                                    'id_option' => 'dark',
                                    'name' => $this->l('Dark', '', 'en'),
                                ],
                                [
                                    'id_option' => 'auto',
                                    'name' => 'Auto',
                                ],
                            ],
                            'id' => 'id_option',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Refresh converted value:', '', 'en'),
                        'desc' => sprintf($this->l('The system will automatically update the conversion value of the invoices (with real-time data), every X minutes. %1$s This feature is helpful whenever a customer takes long time to pay a generated invoice and the selected crypto a volatile coin/token (not stable coin). %1$s %2$s Warning: %3$s Setting this setting to none might create conversion issues, as we advise you to keep it at 5 minutes. %1$s %4$s Do not forget to set up the cronjob in your server %3$s', '', 'en'), '<br/>', '<strong style="color: #f44336;">', '</strong>', '<strong>'),
                        'required' => true,
                        'name' => 'cryptapi_refresh_value_interval',
                        'options' => [
                            'query' => [
                                [
                                    'id_option' => '0',
                                    'name' => $this->l('Never', '', 'en'),
                                ],
                                [
                                    'id_option' => '300',
                                    'name' => $this->l('Every 5 Minutes', '', 'en'),
                                ],
                                [
                                    'id_option' => '600',
                                    'name' => $this->l('Every 10 Minutes', '', 'en'),
                                ],
                                [
                                    'id_option' => '900',
                                    'name' => $this->l('Every 15 Minutes', '', 'en'),
                                ],
                                [
                                    'id_option' => '1800',
                                    'name' => $this->l('Every 30 Minutes', '', 'en'),
                                ],
                                [
                                    'id_option' => '2700',
                                    'name' => $this->l('Every 45 Minutes', '', 'en'),
                                ],
                                [
                                    'id_option' => '3600',
                                    'name' => $this->l('Every 60 Minutes', '', 'en'),
                                ],
                            ],
                            'id' => 'id_option',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Order cancelation timeout:', '', 'en'),
                        'desc' => sprintf($this->l('Selects the amount of time the user has to pay for the order. %1$s When this time is over, an unpaid order will be marked as "Canceled". %1$s %2$s Notice: %3$s If the user still sends money to the generated address, it will still be forwarded to you.', '', 'en'), '<br/>', '<strong>', '</strong>')
                            . '<br/>' . $this->l('A partly paid order is not cancelled: its price stops updating and it waits for your review. With "Never", customers can wait for a better rate before paying the rest, at your own risk.', '', 'en'),
                        'required' => true,
                        'name' => 'cryptapi_order_cancelation_timeout',
                        'options' => [
                            'query' => [
                                [
                                    'id_option' => '0',
                                    'name' => $this->l('Never', '', 'en'),
                                ],
                                [
                                    'id_option' => '900',
                                    'name' => $this->l('15 Minutes', '', 'en'),
                                ],
                                [
                                    'id_option' => '1800',
                                    'name' => $this->l('30 Minutes', '', 'en'),
                                ],
                                [
                                    'id_option' => '2700',
                                    'name' => $this->l('45 Minutes', '', 'en'),
                                ],
                                [
                                    'id_option' => '3600',
                                    'name' => $this->l('1 Hour', '', 'en'),
                                ],
                                [
                                    'id_option' => '21600',
                                    'name' => $this->l('6 Hours', '', 'en'),
                                ],
                                [
                                    'id_option' => '43200',
                                    'name' => $this->l('12 Hours', '', 'en'),
                                ],
                                [
                                    'id_option' => '64800',
                                    'name' => $this->l('18 Hours', '', 'en'),
                                ],
                                [
                                    'id_option' => '86400',
                                    'name' => $this->l('24 Hours', '', 'en'),
                                ],
                            ],
                            'id' => 'id_option',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Disable price conversion:', '', 'en'),
                        'desc' => $this->l('Attention: This option will disable the price conversion for ALL cryptocurrencies! If you check this, pricing will not be converted from the currency of your shop to the cryptocurrency selected by the user, and users will be requested to pay the same value as shown on your shop, regardless of the cryptocurrency selected', '', 'en'),
                        'name' => 'cryptapi_disable_conversion',
                        'options' => [
                            'query' => [
                                [
                                    'id_option' => 0,
                                    'name' => $this->trans('No', [], 'Admin.Global'),
                                ],
                                [
                                    'id_option' => 1,
                                    'name' => $this->trans('Yes', [], 'Admin.Global'),
                                ],
                            ],
                            'id' => 'id_option',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('API Keys', '', 'en'),
                        'name' => 'cryptapi_api_key',
                        'size' => 100,
                        'required' => false,
                        'desc' => sprintf($this->l('Insert here your BlockBee API Key. You can get one here: %1$s. %2$sThis field is optional.%3$s', '', 'en'), '<a href="https://dash.blockbee.io/" target="_blank">https://dash.blockbee.io/</a>', '<strong>', '</strong>'),
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Select cryptocurrencies', '', 'en'),
                        'desc' => sprintf($this->l('Please select the cryptocurrencies you wish to enable. CTRL + Mouse click to select more than one. %1$s %1$s %2$sNotice: %3$sIf you are using BlockBee you can choose if setting the receiving addresses here bellow or in your BlockBee settings page. %1$s In order to set the addresses on plugin settings, you need to select “Address Override” while creating the API key. %1$s In order to set the addresses on BlockBee settings, you need to NOT select “Address Override” while creating the API key.', '', 'en'), '<br/>', '<strong>', '</strong>'),
                        'name' => 'cryptapi_coins',
                        'multiple' => true,
                        'options' => [
                            'query' => $cryptocurrencies,
                            'id' => 'id_option',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'hidden',
                        'name' => 'cryptapi_coins_cache',
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save', '', 'en'),
                    'class' => 'btn btn-default pull-right',
                ],
            ],
        ];

        foreach ($coin_list as $ticker => $coin) {
            $form['form']['input'][] = [
                'type' => 'text',
                'label' => $coin . ' Address',
                'name' => cryptapi::coinAddressConfigKey($ticker),
                'size' => 20,
            ];
        }

        // Build the cronjob URL through the Link class so it respects friendly
        // URLs, SSL and multishop instead of hand-concatenating _PS_BASE_URL_.
        $cronjobUrl = $this->context->link->getModuleLink('cryptapi', 'cronjob', ['nonce' => $default_nonce], true);

        $form['form']['input'][] = [
            'type' => 'text',
            'label' => $this->l('Cronjob Nonce', '', 'en'),
            'desc' => sprintf($this->l('Add this string to your cronjob URL when creating the cronjob in your system. %1$s The request should look like this: %2$s', '', 'en'), '<br/>', '<a href="' . $cronjobUrl . '" target="_blank">' . $cronjobUrl . '</a>'),
            'name' => 'cryptapi_cronjob_nonce',
            'required' => true,
        ];

        $helper = new HelperForm();

        // Module, token and currentIndex
        $helper->table = $this->table;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&' . http_build_query(['configure' => $this->name]);
        $helper->submit_action = 'submit' . $this->name;

        // Default language
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');

        // Creating this array to preselect the currency
        $coins_db = $db->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'cryptapi_coins` WHERE id=1');

        $cryptapi_active = Tools::getValue('cryptapi_active', Configuration::get('cryptapi_active'));
        $cryptapi_checkout_title = Tools::getValue('cryptapi_checkout_title', Configuration::get('cryptapi_checkout_title'));
        $cryptapi_qrcode_size = Tools::getValue('cryptapi_qrcode_size', Configuration::get('cryptapi_qrcode_size'));
        $cryptapi_api_key = Tools::getValue('cryptapi_api_key', Configuration::get('cryptapi_api_key'));
        $cryptapi_add_blockchain_fee = Tools::getValue('cryptapi_add_blockchain_fee', Configuration::get('cryptapi_add_blockchain_fee'));
        $cryptapi_fee_order_percentage = Tools::getValue('cryptapi_fee_order_percentage', Configuration::get('cryptapi_fee_order_percentage'));
        $cryptapi_show_branding = Tools::getValue('cryptapi_show_branding', Configuration::get('cryptapi_show_branding'));
        $cryptapi_color_scheme = Tools::getValue('cryptapi_color_scheme', Configuration::get('cryptapi_color_scheme'));
        $cryptapi_refresh_value_interval = Tools::getValue('cryptapi_refresh_value_interval', Configuration::get('cryptapi_refresh_value_interval'));
        $cryptapi_order_cancelation_timeout = Tools::getValue('cryptapi_order_cancelation_timeout', Configuration::get('cryptapi_order_cancelation_timeout'));
        $cryptapi_disable_conversion = Tools::getValue('cryptapi_disable_conversion', Configuration::get('cryptapi_disable_conversion'));
        $cryptapi_qrcode_setting = Tools::getValue('cryptapi_qrcode_setting', Configuration::get('cryptapi_qrcode_setting'));

        // Load current value into the form
        $helper->fields_value['cryptapi_active'] = is_bool($cryptapi_active) ? 0 : $cryptapi_active;
        $helper->fields_value['cryptapi_checkout_title'] = empty($cryptapi_checkout_title) ? $this->l('Pay with CryptAPI', '', 'en') : $cryptapi_checkout_title;
        $helper->fields_value['cryptapi_qrcode_size'] = empty($cryptapi_qrcode_size) ? '300' : $cryptapi_qrcode_size;
        $helper->fields_value['cryptapi_api_key'] = $cryptapi_api_key;
        $helper->fields_value['cryptapi_add_blockchain_fee'] = is_bool($cryptapi_add_blockchain_fee) ? 0 : $cryptapi_add_blockchain_fee;
        $helper->fields_value['cryptapi_fee_order_percentage'] = empty($cryptapi_fee_order_percentage) && $cryptapi_fee_order_percentage !== 0 ? '0' : $cryptapi_fee_order_percentage;
        $helper->fields_value['cryptapi_show_branding'] = is_bool($cryptapi_show_branding) ? 1 : $cryptapi_show_branding;
        $helper->fields_value['cryptapi_color_scheme'] = $cryptapi_color_scheme;
        $helper->fields_value['cryptapi_refresh_value_interval'] = empty($cryptapi_refresh_value_interval) ? '0' : $cryptapi_refresh_value_interval;
        $helper->fields_value['cryptapi_order_cancelation_timeout'] = $cryptapi_order_cancelation_timeout === false || $cryptapi_order_cancelation_timeout === '' ? '3600' : $cryptapi_order_cancelation_timeout;
        $helper->fields_value['cryptapi_disable_conversion'] = $cryptapi_disable_conversion;
        $helper->fields_value['cryptapi_qrcode_setting'] = $cryptapi_qrcode_setting;
        $helper->fields_value['cryptapi_coins_cache'] = json_encode($cryptocurrencies_api);
        $helper->fields_value['cryptapi_cronjob_nonce'] = $default_nonce;

        if (empty($coins_db)) {
            $helper->fields_value['cryptapi_coins[]'] = '';
        } else {
            $helper->fields_value['cryptapi_coins[]'] = json_decode($coins_db['coins'], true);
        }

        foreach ($coin_list as $ticker => $coin) {
            $key = cryptapi::coinAddressConfigKey($ticker);
            $helper->fields_value[$key] = Tools::getValue($key, Configuration::get($key));
        }

        $warning = '';
        if (empty($coin_list)) {
            $warning = $this->displayWarning($this->l('Could not load the cryptocurrency list from CryptAPI. Reload this page in a few minutes before saving.', '', 'en'));
        }

        return $warning . $this->displayDomainNotice() . $helper->generateForm([$form]);
    }

    /**
     * CryptAPI only creates payment addresses for callbacks on a verified
     * domain, and the callbacks go to the shop that took the order, so the
     * notice names every active shop's domain. Stores with an API key call
     * BlockBee instead, so they don't get the notice. It stays until the
     * merchant clicks its hide button.
     */
    protected function displayDomainNotice()
    {
        if (Configuration::get('cryptapi_domain_verified') || !empty(Configuration::get('cryptapi_api_key'))) {
            return '';
        }

        $ssl = (bool) Configuration::get('PS_SSL_ENABLED');
        $domains = [];
        foreach (Shop::getShops(true) as $shop) {
            // parse_url drops any port, which verification ignores.
            $host = (string) parse_url('http://' . ($ssl ? $shop['domain_ssl'] : $shop['domain']), PHP_URL_HOST);
            if ($host !== '') {
                $domains[$host] = '<code>' . htmlspecialchars($host, ENT_QUOTES, 'UTF-8') . '</code>';
            }
        }

        // Same URL and token as the settings form, so the merchant comes back here.
        $action = AdminController::$currentIndex . '&' . http_build_query([
            'configure' => $this->name,
            'token' => Tools::getAdminTokenLite('AdminModules'),
        ]);

        return '<div class="alert alert-warning">'
            . '<p><strong>' . $this->l('Verify your domain so customers can pay', '', 'en') . '</strong></p>'
            . '<p>' . sprintf($this->l('CryptAPI only creates payment addresses for verified domains. Until you verify %s, customers can\'t pay with CryptAPI. You only need to do this once, with a DNS TXT record or an HTTPS file. Payment addresses you already created keep working.', '', 'en'), implode(', ', $domains)) . '</p>'
            . '<form method="post" action="' . htmlspecialchars($action, ENT_QUOTES, 'UTF-8') . '">'
            . '<a class="btn btn-primary" href="' . self::VERIFY_DOMAIN_URL . '" target="_blank" rel="noopener">' . $this->l('Verify your domain', '', 'en') . '</a> '
            . '<a class="btn btn-default" href="' . self::VERIFY_DOMAIN_GUIDE_URL . '" target="_blank" rel="noopener">' . $this->l('Step-by-step guide', '', 'en') . '</a> '
            . '<button type="submit" name="submitCryptapiHideDomainNotice" value="1" class="btn btn-default">' . $this->l('I\'ve verified my domain, hide this notice', '', 'en') . '</button>'
            . '</form>'
            . '</div>';
    }

    public function hookPaymentReturn($params)
    {
        if (!$this->active) {
            return null;
        }
        return null;
    }

    public function hookPaymentOptions($params)
    {
        if (empty(Configuration::get('cryptapi_active'))) {
            return false;
        }

        if (empty(cryptapi::selectedCoins())) {
            return false;
        }

        if (!$this->checkCurrency($params['cart'])) {
            return false;
        }

        $payment_options = [
            $this->getEmbeddedPaymentOption(),
        ];

        return $payment_options;
    }

    public function checkCurrency($cart)
    {
        $currency_order = new Currency($cart->id_currency);
        $currencies_module = $this->getCurrency($cart->id_currency);

        if (is_array($currencies_module)) {
            foreach ($currencies_module as $currency_module) {
                if ($currency_order->id == $currency_module['id_currency']) {
                    return true;
                }
            }
        }

        return false;
    }

    public function getEmbeddedPaymentOption()
    {
        if (!Configuration::get('cryptapi_active')) {
            return false;
        }
        $coins = [];

        $selected = cryptapi::selectedCoins();

        // The coin names are saved with the settings, after the active flag.
        // If they are missing (a save that stopped partway, or settings from
        // an older version), show the tickers rather than no coins at all.
        $names = json_decode((string) Configuration::get('cryptapi_coins_cache'), true);
        if (!is_array($names)) {
            $names = [];
            foreach ($selected as $ticker) {
                $names[$ticker] = strtoupper($ticker);
            }
        }

        foreach ($names as $ticker => $coin) {
            if (!in_array((string) $ticker, $selected, true)) {
                continue;
            }

            if (!empty(Configuration::get(cryptapi::coinAddressConfigKey($ticker))) || !empty(Configuration::get('cryptapi_api_key'))) {
                $coins[] = [
                    'ticker' => $ticker,
                    'coin' => $coin,
                ];
            }
        }

        $embeddedOption = new \PrestaShop\PrestaShop\Core\Payment\PaymentOption();
        $embeddedOption->setCallToActionText(Configuration::get('cryptapi_checkout_title') ?: $this->l('Pay with CryptAPI', '', 'en'))->setForm($this->generatePaymentForm($coins));

        return $embeddedOption;
    }

    protected function generatePaymentForm($coins)
    {
        $this->context->smarty->assign([
            'action' => $this->context->link->getModuleLink($this->name, 'validation', [], true),
            'cryptocurrencies' => $coins,
            'cryptapi_token' => Tools::getToken('cryptapi_validation'),
            'js_dir' => Media::getJSPath(_PS_MODULE_DIR_ . '/cryptapi/views/js/cryptapi_cart.js'),
        ]);

        return $this->context->smarty->fetch('module:cryptapi/views/templates/front/payment_form.tpl');
    }

    public function addOrderState()
    {
        if (!Configuration::get(self::CRYPTAPI_WAITING) || !Validate::isLoadedObject(new OrderState(Configuration::get(self::CRYPTAPI_WAITING)))) {
            $order_state = new OrderState();
            $order_state->name = [];
            foreach (Language::getLanguages() as $language) {
                switch (Tools::strtolower($language['iso_code'])) {
                    case 'fr':
                        $order_state->name[$language['id_lang']] = pSQL('En attente de paiement CryptAPI');
                        break;
                    case 'es':
                        $order_state->name[$language['id_lang']] = pSQL('Esperando pago CryptAPI');
                        break;
                    case 'de':
                        $order_state->name[$language['id_lang']] = pSQL('Warten auf CryptAPI-Zahlung');
                        break;
                    case 'nl':
                        $order_state->name[$language['id_lang']] = pSQL('Wachten op CryptAPI-betaling');
                        break;
                    case 'it':
                        $order_state->name[$language['id_lang']] = pSQL('In attesa del pagamento CryptAPI');
                        break;
                    case 'pt':
                        $order_state->name[$language['id_lang']] = pSQL('Aguardando o pagamento da CryptAPI');
                        break;

                    default:
                        $order_state->name[$language['id_lang']] = pSQL('Waiting for CryptAPI payment');
                        break;
                }
            }
            $order_state->invoice = false;
            $order_state->send_email = false;
            $order_state->logable = false;
            $order_state->color = '#258ecd';
            $order_state->module_name = $this->name;
            if ($order_state->add()) {
                $source = __DIR__ . '/views/img/cryptapi_payment.png';
                $destination = _PS_ROOT_DIR_ . '/img/os/' . (int) $order_state->id . '.png';
                copy($source, $destination);
            }

            Configuration::updateValue(self::CRYPTAPI_WAITING, $order_state->id);
        }

        return true;
    }

    public static function coinAddressConfigKey($ticker)
    {
        return 'cryptapi_' . preg_replace('/[^a-zA-Z0-9_]/', '_', (string) $ticker) . '_address';
    }

    public static function validateCryptoAddress($ticker, $address)
    {
        $address = trim($address);

        if ($address === '') {
            return true;
        }

        if (preg_match('/\s/', $address) === 1) {
            return false;
        }

        $len = strlen($address);
        if ($len < 20 || $len > 130) {
            return false;
        }

        if (preg_match('/^[\x21-\x7E]+$/', $address) !== 1) {
            return false;
        }

        $patterns = [
            'btc' => ['/^[13][a-km-zA-HJ-NP-Z1-9]{25,34}$/', '/^bc1[ac-hj-np-z02-9]{8,87}$/'],
            'bch' => ['/^[13][a-km-zA-HJ-NP-Z1-9]{25,34}$/', '/^(bitcoincash:)?[qp][a-z0-9]{41,42}$/'],
            'ltc' => ['/^[LM3][a-km-zA-HJ-NP-Z1-9]{26,33}$/', '/^ltc1[ac-hj-np-z02-9]{8,87}$/'],
            'doge' => ['/^D[5-9A-HJ-NP-U][a-km-zA-HJ-NP-Z1-9]{32}$/'],
            'eth' => ['/^0x[a-fA-F0-9]{40}$/'],
            'trx' => ['/^T[1-9A-HJ-NP-Za-km-z]{33}$/'],
            'xmr' => ['/^[48][0-9AB][1-9A-HJ-NP-Za-km-z]{93}$/'],
            'iota' => ['/^iota1[a-z0-9]{59}$/'],
            'miota' => ['/^iota1[a-z0-9]{59}$/'],
            'xrp' => ['/^r[1-9A-HJ-NP-Za-km-z]{24,34}$/'],
        ];

        $tickerLower = strtolower($ticker);

        $family = $tickerLower;
        if (strpos($tickerLower, '_') !== false) {
            $parts = explode('_', $tickerLower);
            $family = end($parts);
        }
        if (in_array($family, ['polygon', 'bsc', 'matic', 'arbitrum', 'optimism', 'avax'], true)) {
            $family = 'eth';
        }

        if (!isset($patterns[$family])) {
            return true;
        }

        foreach ($patterns[$family] as $regex) {
            if (preg_match($regex, $address) === 1) {
                return true;
            }
        }

        return false;
    }

    public static function isConversionDisabled()
    {
        return (int) Configuration::get('cryptapi_disable_conversion') === 1;
    }

    /**
     * Whitelist check: is the given coin ticker part of the merchant's enabled
     * coin set (the selection stored in the cryptapi_coins table)? Used to reject
     * arbitrary request-supplied coins before they reach the API helper.
     */
    public static function isEnabledCoin($coin)
    {
        if (empty($coin) || !is_string($coin)) {
            return false;
        }

        return in_array($coin, cryptapi::selectedCoins(), true);
    }

    /**
     * The coin tickers the merchant enabled, as strings. Empty when none are
     * saved or the saved row can't be read.
     */
    public static function selectedCoins()
    {
        $row = Db::getInstance()->getRow('SELECT `coins` FROM `' . _DB_PREFIX_ . 'cryptapi_coins` WHERE id=1');
        if (empty($row) || empty($row['coins'])) {
            return [];
        }

        $selected = json_decode($row['coins'], true);
        if (!is_array($selected)) {
            return [];
        }

        return array_map('strval', $selected);
    }

    public static function authorizeOrderAccess($order, $providedKey = null)
    {
        if (!Validate::isLoadedObject($order)) {
            return false;
        }

        $context = Context::getContext();
        if (!empty($context->customer) && (int) $context->customer->id > 0
            && (int) $order->id_customer === (int) $context->customer->id) {
            return true;
        }

        if (!empty($providedKey) && is_string($providedKey)
            && hash_equals((string) $order->secure_key, (string) $providedKey)) {
            return true;
        }

        // No order-intrinsic fallback: even legacy (pre-1.3.0) orders require a
        // real caller secret. The order's secure_key exists regardless of whether
        // the emailed URL carried it, so a legitimate owner can still be granted
        // access above via the session-owner check or a valid &key= secure_key.
        return false;
    }

    public static function addPaymentResponse($order_id, $params)
    {
        Db::getInstance()->insert('cryptapi_order', [
            'order_id' => (int) $order_id,
            'response' => $params,
        ]);
    }

    public static function getPaymentResponse($orderId)
    {
        $row = Db::getInstance()->getRow(
            'SELECT `response` FROM `' . _DB_PREFIX_ . 'cryptapi_order` WHERE order_id=' . (int) $orderId
        );

        if (empty($row) || !isset($row['response'])) {
            return null;
        }

        return $row['response'];
    }

    public static function updatePaymentResponse($order_id, $param, $value)
    {
        $metaData = cryptapi::getPaymentResponse($order_id);
        if (!empty($metaData)) {
            $metaData = json_decode($metaData, true);
            $metaData[$param] = $value;
            $paymentData = json_encode($metaData);

            Db::getInstance()->update(
                'cryptapi_order',
                ['response' => $paymentData],
                'order_id=' . (int) $order_id
            );
        }
    }

    public static function getAllOrders()
    {
        $states = array_values(array_unique(array_filter([
            (int) Configuration::get(self::CRYPTAPI_WAITING),
            (int) Configuration::get('PS_OS_OUTOFSTOCK_UNPAID'),
        ])));
        if (empty($states)) {
            return [];
        }

        // Get only CryptAPI Payments that are waiting for payment
        $orders = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'orders` WHERE module="cryptapi" AND current_state IN (' . implode(',', $states) . ')'
        );

        return $orders;
    }

    public static function cryptapiCronjob()
    {
        $value_refresh = (int) Configuration::get('cryptapi_refresh_value_interval');

        $orders = cryptapi::getAllOrders();
        if (empty($orders)) {
            return;
        }

        foreach ($orders as $order) {
            cryptapi::processOrderTick($order, $value_refresh);
        }
    }

    public static function processOrderTick($order, $value_refresh = null)
    {
        if ($value_refresh === null) {
            $value_refresh = (int) Configuration::get('cryptapi_refresh_value_interval');
        }

        $orderId = (int) $order['id_order'];
        $responseJson = cryptapi::getPaymentResponse($orderId);
        $metaData = $responseJson !== null ? json_decode($responseJson, true) : null;

        if (!cryptapi::isWaitingForPayment($order['current_state'], $metaData)) {
            return;
        }

        if ($value_refresh !== 0
            || cryptapi::syncOrderTotal($metaData, isset($order['total_paid']) ? $order['total_paid'] : null, false)) {
            cryptapi::refreshOrderValue($orderId, $value_refresh);

            // A re-quote can lower the total below what was already paid, and
            // no callback may come after it: settle the order here.
            if (cryptapi::settleIfCovered($orderId)) {
                return;
            }

            $responseJson = cryptapi::getPaymentResponse($orderId);
            $metaData = $responseJson !== null ? json_decode($responseJson, true) : null;
        }

        if (!is_array($metaData) || empty($metaData['cryptapi_last_price_update'])) {
            return;
        }

        if (!cryptapi::deadlinePassed($metaData)) {
            return;
        }

        if (empty($metaData['cryptapi_history'])) {
            cryptapi::cancelUnpaid($orderId);
        } elseif (cryptapi::isExpired($metaData) && empty($metaData['cryptapi_expired'])) {
            $db = Db::getInstance();
            $metaData = cryptapi::lockPaymentRow($db, $orderId);

            if ($metaData !== null) {
                if (cryptapi::isExpired($metaData) && empty($metaData['cryptapi_expired'])) {
                    $metaData['cryptapi_expired'] = 1;
                    cryptapi::savePaymentRow($db, $orderId, $metaData);
                    cryptapi::logExpired($orderId);
                } else {
                    $db->execute('ROLLBACK');
                }
            }
        }
    }

    /**
     * Cancels an order nobody paid in time. Under the payment row lock, like
     * the callback, so a payment being recorded right now isn't cancelled.
     */
    private static function cancelUnpaid($orderId)
    {
        $orderId = (int) $orderId;
        $db = Db::getInstance();
        $metaData = cryptapi::lockPaymentRow($db, $orderId);

        if ($metaData === null) {
            return;
        }

        Cache::clean('objectmodel_Order_' . $orderId . '_*');
        $order = new Order($orderId);

        if (!empty($metaData['cryptapi_history']) || !Validate::isLoadedObject($order)
            || !cryptapi::isWaitingForPayment($order->getCurrentState(), $metaData)) {
            $db->execute('ROLLBACK');

            return;
        }

        try {
            $history = new OrderHistory();
            $history->id_order = $orderId;
            $history->changeIdOrderState((int) Configuration::get('PS_OS_CANCELED'), $orderId, false);
            $history->add();
            $db->execute('COMMIT');
        } catch (\Throwable $e) {
            $db->execute('ROLLBACK');
            PrestaShopLogger::addLog('CryptAPI: could not cancel an unpaid order: ' . $e->getMessage(), 3, null, 'Order', $orderId, true);

            return;
        }

        try {
            $history->sendEmail($order);
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('CryptAPI: order cancelled but the email failed: ' . $e->getMessage(), 2, null, 'Order', $orderId, true);
        }
    }

    /**
     * Whether an order is waiting for payment. Includes PS_OS_OUTOFSTOCK_UNPAID
     * only when cryptapi_timeout was recorded, so backordered orders from
     * before the update keep their previous behaviour.
     */
    public static function isWaitingForPayment($stateId, $metaData = null)
    {
        $stateId = (int) $stateId;
        if ($stateId <= 0) {
            return false;
        }

        if ($stateId === (int) Configuration::get(self::CRYPTAPI_WAITING)) {
            return true;
        }

        $outOfStock = (int) Configuration::get('PS_OS_OUTOFSTOCK_UNPAID');

        return $outOfStock > 0
            && $stateId === $outOfStock
            && is_array($metaData)
            && isset($metaData['cryptapi_timeout']);
    }

    /**
     * Whether the order is paid, also once the store has moved it on (being
     * prepared, shipped, delivered): PrestaShop marks those states as paid.
     */
    public static function isOrderPaid($order)
    {
        $state = $order->getCurrentOrderState();

        return (int) $order->getCurrentState() === (int) Configuration::get('PS_OS_PAYMENT')
            || (is_object($state) && !empty($state->paid));
    }

    /**
     * Seconds the customer has to pay; 0 means no limit. One hour until the
     * store owner saves the setting.
     */
    public static function orderTimeout()
    {
        $timeout = Configuration::get('cryptapi_order_cancelation_timeout');

        return $timeout === false || $timeout === null || $timeout === '' ? 3600 : max(0, (int) $timeout);
    }

    /**
     * When the time to pay for an order runs out, or null without a limit.
     */
    public static function paymentDeadline($metaData)
    {
        // Pre-update orders that already have a payment (and weren't marked
        // expired) keep the old rules with no time limit.
        if (!isset($metaData['cryptapi_timeout']) && !empty($metaData['cryptapi_history']) && empty($metaData['cryptapi_expired'])) {
            return null;
        }

        // The time to pay set when the order was placed: a later change of the
        // setting doesn't move it. Older orders didn't save it.
        $timeout = isset($metaData['cryptapi_timeout']) ? (int) $metaData['cryptapi_timeout'] : cryptapi::orderTimeout();

        if ($timeout <= 0 || empty($metaData['cryptapi_order_created'])) {
            return null;
        }

        return (int) $metaData['cryptapi_order_created'] + $timeout;
    }

    public static function deadlinePassed($metaData)
    {
        $deadline = cryptapi::paymentDeadline($metaData);

        return $deadline !== null && time() > $deadline;
    }

    /**
     * What is still due, counting only the payments first seen within the time
     * limit, even if they confirm later. Without this, a customer could pay a
     * part, wait for a better rate and pay less than the order's value.
     */
    public static function calcInTime($metaData, $total)
    {
        $history = isset($metaData['cryptapi_history']) ? $metaData['cryptapi_history'] : [];
        $deadline = cryptapi::paymentDeadline($metaData);

        if ($deadline !== null && !empty($history)) {
            $history = array_filter($history, function ($item) use ($deadline) {
                return isset($item['timestamp']) && (int) $item['timestamp'] <= $deadline;
            });
        }

        $current = cryptapi::calcOrder($history, $total, $metaData['cryptapi_total_fiat']);

        $previousTotal = CryptAPIHelper::positive_amount(
            isset($metaData['cryptapi_previous_total']) ? $metaData['cryptapi_previous_total'] : null
        );
        $until = isset($metaData['cryptapi_previous_total_until']) ? (int) $metaData['cryptapi_previous_total_until'] : 0;

        // Accept the previous price for 5 minutes after an update, only when
        // payments seen up to that time cover it.
        if ($previousTotal !== null && $until > 0 && !empty($history) && CryptAPIHelper::positive_amount($total, 8) !== null) {
            $grace = array_filter($history, function ($item) use ($until) {
                return isset($item['timestamp']) && (int) $item['timestamp'] <= $until;
            });
            $prev = cryptapi::calcOrder($grace, $previousTotal, $metaData['cryptapi_total_fiat']);

            if (bccomp($prev['remaining_pending'], '0', 8) <= 0
                && bccomp($prev['remaining'], $current['remaining'], 8) < 0) {
                return $prev;
            }
        }

        return $current;
    }

    /**
     * Whether confirmed payments exceed the current total by more than 5% of
     * it and by more than the coin's minimum.
     */
    public static function isOverpaid($history, $cryptoTotal, $minTx)
    {
        if (empty($history)) {
            return false;
        }

        $confirmed = '0';
        foreach ($history as $item) {
            if (isset($item['pending']) && (int) $item['pending'] === 0) {
                $paid = CryptAPIHelper::positive_amount(isset($item['value_paid']) ? $item['value_paid'] : null, 8);
                if ($paid !== null) {
                    $confirmed = bcadd($confirmed, $paid, 8);
                }
            }
        }

        $over = bcsub($confirmed, $cryptoTotal, 8);
        $min = CryptAPIHelper::positive_amount($minTx, 8);

        return bccomp($over, bcmul($cryptoTotal, '0.05', 10), 10) > 0
            && bccomp($over, $min !== null ? $min : '0', 8) > 0;
    }

    /**
     * Whether the time ran out before enough was paid, for an order still
     * waiting for payment. Not while payments that came in time, confirmed or
     * not, cover the total.
     */
    public static function isExpired($metaData)
    {
        $total = CryptAPIHelper::positive_amount(isset($metaData['cryptapi_total']) ? $metaData['cryptapi_total'] : null);

        if ($total === null || !cryptapi::deadlinePassed($metaData)) {
            return false;
        }

        $calc = cryptapi::calcInTime($metaData, $total);

        return bccomp($calc['remaining_pending'], '0', 8) > 0;
    }

    public static function logExpired($orderId)
    {
        PrestaShopLogger::addLog('CryptAPI: the time to pay ran out before the order was fully paid, so it was not marked as paid. Please review the payments received.', 2, null, 'Order', (int) $orderId, true);
    }

    /**
     * Re-quotes an unpaid order once its refresh interval has passed. The
     * status poll calls this every 5 s, from each page the shopper has open,
     * and the cron job calls it too, so:
     * - one re-quote per order at a time (GET_LOCK with no wait: a busy poll
     *   skips it; NULL, no lock function, carries on);
     * - the slot (cryptapi_last_price_update) is claimed before any API call;
     * - each read and write of the payment row happens under the same
     *   SELECT ... FOR UPDATE row lock the callback uses, so neither can
     *   overwrite the other's changes;
     * - a failed or invalid quote keeps the previous total and QR code.
     */
    public static function refreshOrderValue($orderId, $value_refresh)
    {
        $orderId = (int) $orderId;
        $db = Db::getInstance();
        $lockName = pSQL('cryptapi_refresh_' . $orderId);
        $locked = $db->getValue("SELECT GET_LOCK('" . $lockName . "', 0)", false);

        if ((string) $locked === '0') {
            return;
        }

        try {
            cryptapi::refreshOrderValueLocked($db, $orderId, (int) $value_refresh);
        } finally {
            if ((string) $locked === '1') {
                $db->getValue("SELECT RELEASE_LOCK('" . $lockName . "')", false);
            }
        }
    }

    /**
     * Adjusts stored fiat and crypto totals when the order's total_paid changed,
     * keeping the existing rate. Pass $apply = false to only check.
     */
    public static function syncOrderTotal(&$metaData, $orderTotal, $apply = true)
    {
        if (!is_array($metaData)) {
            return false;
        }

        $saved = CryptAPIHelper::positive_amount(
            isset($metaData['cryptapi_order_total']) ? $metaData['cryptapi_order_total'] : null,
            8
        );
        $current = CryptAPIHelper::positive_amount($orderTotal, 8);
        $cryptoTotal = CryptAPIHelper::positive_amount(
            isset($metaData['cryptapi_total']) ? $metaData['cryptapi_total'] : null,
            8
        );
        $oldFiat = CryptAPIHelper::positive_amount(
            isset($metaData['cryptapi_total_fiat']) ? $metaData['cryptapi_total_fiat'] : null,
            8
        );

        if ($saved === null || $current === null || $cryptoTotal === null || $oldFiat === null
            || bccomp($current, $saved, 8) === 0) {
            return false;
        }

        // Shift the cart fiat total by this order's change so split orders and
        // flat fees are not scaled by one order's ratio.
        $newFiat = CryptAPIHelper::positive_amount(bcadd($oldFiat, bcsub($current, $saved, 8), 8), 8);
        if ($newFiat === null) {
            return false;
        }

        $scaled = CryptAPIHelper::positive_amount(bcdiv(bcmul($cryptoTotal, $newFiat, 16), $oldFiat, 8), 8);
        if ($scaled === null) {
            return false;
        }

        if (!$apply) {
            return true;
        }

        $metaData['cryptapi_total'] = $scaled;

        $previous = CryptAPIHelper::positive_amount(
            isset($metaData['cryptapi_previous_total']) ? $metaData['cryptapi_previous_total'] : null,
            8
        );
        if ($previous !== null) {
            $scaledPrevious = CryptAPIHelper::positive_amount(bcdiv(bcmul($previous, $newFiat, 16), $oldFiat, 8), 8);
            if ($scaledPrevious !== null) {
                $metaData['cryptapi_previous_total'] = $scaledPrevious;
            }
        }

        $metaData['cryptapi_total_fiat'] = $newFiat;
        $metaData['cryptapi_order_total'] = (string) $orderTotal;

        return true;
    }

    private static function refreshOrderValueLocked($db, $orderId, $value_refresh)
    {
        // 1. Under the row lock: check order total change and refresh interval.
        // Scale first so any price quote after it uses the new total and a
        // failed quote cannot lose the change.
        $metaData = cryptapi::lockPaymentRow($db, $orderId);
        if ($metaData === null) {
            return;
        }

        Cache::clean('objectmodel_Order_' . $orderId . '_*');
        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order) || !cryptapi::isWaitingForPayment($order->getCurrentState(), $metaData)) {
            $db->execute('ROLLBACK');

            return;
        }

        $intervalElapsed = $value_refresh > 0
            && !empty($metaData['cryptapi_last_price_update'])
            && (int) $metaData['cryptapi_last_price_update'] + $value_refresh <= time();
        $scaled = cryptapi::syncOrderTotal($metaData, $order->total_paid);

        if (!$scaled && !$intervalElapsed) {
            $db->execute('ROLLBACK');

            return;
        }

        $requote = $intervalElapsed && cryptapi::canRequote($metaData);
        if ($intervalElapsed) {
            $metaData['cryptapi_last_price_update'] = time();
        }
        cryptapi::savePaymentRow($db, $orderId, $metaData);

        if (!$requote && !$scaled) {
            return;
        }

        // 2. Quote (if due) and build QR code without holding the row lock.
        // This runs inside a shopper's request, so each API call gets 10 s.
        $quote = null;
        if ($requote) {
            $quote = cryptapi::requoteOrder($order, $metaData, 10);
            if ($quote === null && !$scaled) {
                return;
            }
        }

        $targetTotal = $quote !== null
            ? $quote
            : CryptAPIHelper::positive_amount(isset($metaData['cryptapi_total']) ? $metaData['cryptapi_total'] : null, 8);

        $history = isset($metaData['cryptapi_history']) ? $metaData['cryptapi_history'] : [];
        $qrCode = null;
        if ($targetTotal !== null) {
            $calc = cryptapi::calcOrder($history, $targetTotal, $metaData['cryptapi_total_fiat']);
            $remainingPending = $calc['remaining_pending'];

            if (bccomp($remainingPending, '0', 8) > 0) {
                $minTx = CryptAPIHelper::positive_amount(isset($metaData['cryptapi_min']) ? $metaData['cryptapi_min'] : null, 8);
                $qrAmount = ($minTx !== null && bccomp($remainingPending, $minTx, 8) < 0) ? $minTx : $remainingPending;
                $qr = CryptAPIHelper::get_static_qrcode($metaData['cryptapi_address'], $metaData['cryptapi_currency'], $qrAmount, Configuration::get('cryptapi_qrcode_size'), 10);

                if (is_array($qr) && !empty($qr['qr_code'])) {
                    $qrCode = $qr['qr_code'];
                } elseif ($scaled && !empty($metaData['cryptapi_qr_code'])) {
                    // Never keep a QR code with the old amount; fall back to the address-only code.
                    $qrCode = $metaData['cryptapi_qr_code'];
                }
            }
        }

        if ($quote === null && $qrCode === null) {
            return;
        }

        // 3. Apply under the row lock, re-checked: a callback may have run
        // while we were quoting or fetching the QR code.
        $fresh = cryptapi::lockPaymentRow($db, $orderId);
        if ($fresh === null) {
            return;
        }

        $origOrderTotal = isset($metaData['cryptapi_order_total']) ? $metaData['cryptapi_order_total'] : null;
        $freshOrderTotal = isset($fresh['cryptapi_order_total']) ? $fresh['cryptapi_order_total'] : null;
        $quoteApplied = false;

        if ($quote !== null && $freshOrderTotal === $origOrderTotal && cryptapi::canRequote($fresh)) {
            $previous = CryptAPIHelper::positive_amount(isset($fresh['cryptapi_total']) ? $fresh['cryptapi_total'] : null, 8);
            if ($previous !== null) {
                $fresh['cryptapi_previous_total'] = $previous;
                $fresh['cryptapi_previous_total_until'] = time() + 300;
            }

            $fresh['cryptapi_total'] = $quote;
            unset($fresh['cryptapi_total_unavailable']);
            $quoteApplied = true;
        }

        // The QR code was built from the history and total read in step 1; skip
        // it if a callback or another total change updated them since.
        $freshHistory = isset($fresh['cryptapi_history']) ? $fresh['cryptapi_history'] : [];
        $qrApplied = false;
        if ($qrCode !== null && $freshHistory == $history && $freshOrderTotal === $origOrderTotal
            && ($quote === null || $quoteApplied)) {
            $fresh['cryptapi_qr_code_value'] = $qrCode;
            $qrApplied = true;
        }

        if ($quoteApplied || $qrApplied) {
            cryptapi::savePaymentRow($db, $orderId, $fresh);
        } else {
            $db->execute('ROLLBACK');
        }
    }

    /**
     * Whether the stored payment data shows confirmed payments covering the
     * total. Only reads.
     */
    private static function isCovered($metaData)
    {
        $total = CryptAPIHelper::positive_amount(isset($metaData['cryptapi_total']) ? $metaData['cryptapi_total'] : null);
        $history = isset($metaData['cryptapi_history']) ? $metaData['cryptapi_history'] : [];

        if ($total === null || empty($history)) {
            return false;
        }

        $calc = cryptapi::calcInTime($metaData, $total);

        return bccomp($calc['remaining'], '0', 8) <= 0;
    }

    /**
     * Marks the order paid when its confirmed payments already cover the
     * total. The callback normally does this, but a re-quote can lower the
     * total below what was paid after the last callback, and then no callback
     * comes to settle the order. Only an order still waiting for payment and
     * never paid before, and under the payment row lock, like the callback,
     * so the two can't both finalize it.
     */
    public static function settleIfCovered($orderId)
    {
        $orderId = (int) $orderId;

        // Check first without the row lock: the status page calls this on every
        // poll, and the lock would wait behind a callback's slow API calls.
        $responseJson = cryptapi::getPaymentResponse($orderId);
        $peek = $responseJson !== null ? json_decode($responseJson, true) : null;

        if (!is_array($peek) || !cryptapi::isCovered($peek)) {
            return false;
        }

        $db = Db::getInstance();
        $metaData = cryptapi::lockPaymentRow($db, $orderId);

        if ($metaData === null) {
            return false;
        }

        Cache::clean('objectmodel_Order_' . $orderId . '_*');
        $order = new Order($orderId);

        if (!Validate::isLoadedObject($order) || !cryptapi::isWaitingForPayment($order->getCurrentState(), $metaData)
            || $order->hasBeenPaid() || !cryptapi::isCovered($metaData)) {
            $db->execute('ROLLBACK');

            return false;
        }

        try {
            $orderHistory = new OrderHistory();
            $orderHistory->id_order = $orderId;
            // true: link the payments the callbacks added to the new invoice.
            $orderHistory->changeIdOrderState((int) Configuration::get('PS_OS_PAYMENT'), $orderId, true);
            $orderHistory->add();
            $db->execute('COMMIT');
        } catch (\Throwable $e) {
            $db->execute('ROLLBACK');
            PrestaShopLogger::addLog('CryptAPI: could not finalize a covered order: ' . $e->getMessage(), 3, null, 'Order', $orderId, true);

            return false;
        }

        PrestaShopLogger::addLog('CryptAPI: order finalized as paid: confirmed payments cover the updated total', 1, null, 'Order', $orderId, true);

        try {
            $orderHistory->sendEmail(new Order($orderId));
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('CryptAPI: order state saved but confirmation email failed: ' . $e->getMessage(), 2, null, 'Order', $orderId, true);
        }

        return true;
    }

    /**
     * True when the order's total may be re-quoted: always when no valid total
     * is stored (nothing to protect), otherwise only within the time to pay and
     * while no unconfirmed payment is in flight. remaining counts confirmed payments only and
     * remaining_pending counts pending ones too, so they differ exactly while
     * a payment is unconfirmed; re-quoting then would move the amount a
     * shopper is part-way through paying.
     */
    private static function canRequote($metaData)
    {
        $total = CryptAPIHelper::positive_amount(isset($metaData['cryptapi_total']) ? $metaData['cryptapi_total'] : null);
        if ($total === null) {
            return true;
        }

        if (cryptapi::deadlinePassed($metaData)) {
            return false;
        }

        $history = isset($metaData['cryptapi_history']) ? $metaData['cryptapi_history'] : [];
        $calc = cryptapi::calcOrder($history, $total, $metaData['cryptapi_total_fiat']);

        return bccomp($calc['remaining'], $calc['remaining_pending'], 8) === 0
            && bccomp($calc['remaining_pending'], '0', 8) > 0;
    }

    /**
     * Quotes the order's fiat total in the ORDER's currency. 1.5.0 quoted
     * total_paid as the shop's default currency, so on a shop whose default
     * currency is weaker than the one the shopper paid in, the first refresh
     * cut the amount owed. Returns the new total, or null if the quote failed.
     */
    public static function requoteOrder($order, $metaData, $timeout = 30)
    {
        if (empty($metaData['cryptapi_currency'])) {
            return null;
        }

        // The fiat total quoted at checkout (it includes the fee); total_paid
        // only for rows that lack it.
        $fiat = CryptAPIHelper::positive_amount(isset($metaData['cryptapi_total_fiat']) ? $metaData['cryptapi_total_fiat'] : null, 8);
        if ($fiat === null) {
            $fiat = CryptAPIHelper::positive_amount((string) $order->total_paid, 8);
        }
        if ($fiat === null) {
            return null;
        }

        return CryptAPIHelper::positive_amount(CryptAPIHelper::get_conversion(
            cryptapi::orderCurrencyCode($order),
            $metaData['cryptapi_currency'],
            $fiat,
            cryptapi::isConversionDisabled(),
            $timeout
        ));
    }

    /**
     * The ISO code of the order's own currency, lower case, falling back to
     * the shop default.
     */
    public static function orderCurrencyCode($order)
    {
        $currency = new Currency((int) $order->id_currency);

        if (!Validate::isLoadedObject($currency)) {
            $currency = Currency::getDefaultCurrency();
        }

        return strtolower($currency->iso_code);
    }

    /**
     * Starts a transaction and returns the order's payment data with its row
     * locked (SELECT ... FOR UPDATE, as the callback does), or null after a
     * rollback. The caller ends the transaction with savePaymentRow() or
     * ROLLBACK.
     */
    private static function lockPaymentRow($db, $orderId)
    {
        $db->execute('START TRANSACTION');

        try {
            $rows = $db->executeS(
                'SELECT `response` FROM `' . _DB_PREFIX_ . 'cryptapi_order` WHERE order_id=' . (int) $orderId . ' LIMIT 1 FOR UPDATE',
                true,
                false
            );
        } catch (Exception $e) {
            $db->execute('ROLLBACK');

            return null;
        }

        $metaData = !empty($rows[0]['response']) ? json_decode($rows[0]['response'], true) : null;

        if (!is_array($metaData)) {
            $db->execute('ROLLBACK');

            return null;
        }

        return $metaData;
    }

    private static function savePaymentRow($db, $orderId, $metaData)
    {
        $saved = $db->update(
            'cryptapi_order',
            ['response' => pSQL(json_encode($metaData), true)],
            'order_id=' . (int) $orderId
        );

        $db->execute($saved ? 'COMMIT' : 'ROLLBACK');
    }

    public static function generateNonce($len = 32)
    {
        $data = str_split('abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789');
        $max = count($data) - 1;

        $nonce = [];
        for ($i = 0; $i < $len; ++$i) {
            $nonce[] = $data[random_int(0, $max)];
        }

        return implode('', $nonce);
    }

    public static function calcOrder($history, $total, $total_fiat)
    {
        $already_paid = 0;
        $already_paid_fiat = 0;
        $remaining = $total;
        $remaining_pending = $total;
        $remaining_fiat = $total_fiat;

        if (!empty($history)) {
            foreach ($history as $uuid => $item) {
                if ((int) $item['pending'] === 0) {
                    $remaining = bcsub(CryptAPIHelper::sig_fig($remaining, 6), $item['value_paid'], 8);
                }

                $remaining_pending = bcsub(CryptAPIHelper::sig_fig($remaining_pending, 6), $item['value_paid'], 8);
                $remaining_fiat = bcsub(CryptAPIHelper::sig_fig($remaining_fiat, 6), $item['value_paid_fiat'], 8);

                $already_paid = bcadd(CryptAPIHelper::sig_fig($already_paid, 6), $item['value_paid'], 8);
                $already_paid_fiat = bcadd(CryptAPIHelper::sig_fig($already_paid_fiat, 6), $item['value_paid_fiat'], 8);
            }
        }

        return [
            'already_paid' => (string) $already_paid,
            'already_paid_fiat' => (string) $already_paid_fiat,
            'remaining' => (string) $remaining,
            'remaining_pending' => (string) $remaining_pending,
            'remaining_fiat' => (string) $remaining_fiat,
        ];
    }

    public static function sendMail($orderId)
    {
        $order = new Order((int) $orderId);
        $customer = $order->getCustomer();
        $customerMail = $customer->email;
        $customerName = $customer->firstname . ' ' . $customer->lastname;

        $responseJson = cryptapi::getPaymentResponse($orderId);
        if ($responseJson === null) {
            return;
        }
        $metaData = json_decode($responseJson, true);
        if (!is_array($metaData)) {
            return;
        }

        Mail::Send(
            (int) $order->id_lang,
            'cryptapi_link',
            Translate::getModuleTranslation('cryptapi', 'New Order %1$s. Please send a %2$s payment', 'cryptapi', [
                $order->reference, strtoupper($metaData['cryptapi_currency']),
            ]),
            [
                '{email}' => Configuration::get('PS_SHOP_EMAIL'),
                '{firstname}' => $customer->firstname,
                '{lastname}' => $customer->lastname,
                '{order}' => $order->reference,
                '{coin}' => strtoupper($metaData['cryptapi_currency']),
                '{url}' => $metaData['cryptapi_payment_url'],
            ],
            $customerMail,
            $customerName,
            Configuration::get('PS_SHOP_EMAIL'),
            Configuration::get('PS_SHOP_NAME'),
            null,
            null,
            _PS_MODULE_DIR_ . 'cryptapi/mails'
        );
    }

    public function hookDisplayAdminOrderTabContent($params)
    {
        if (version_compare(_PS_VERSION_, '1.7.7.4', '>=')) {
            $order = new Order($params['id_order']);
        } else {
            $order = $params['order'];
        }

        if ($order->module != 'cryptapi') {
            return;
        }

        $responseJson = cryptapi::getPaymentResponse($order->id);
        $metaData = $responseJson !== null ? json_decode($responseJson, true) : null;
        if (!is_array($metaData)) {
            return;
        }
        $history = isset($metaData['cryptapi_history']) ? $metaData['cryptapi_history'] : [];

        $expired = (!empty($metaData['cryptapi_expired']) || (!empty($history) && cryptapi::isExpired($metaData)))
            && cryptapi::isWaitingForPayment($order->getCurrentState(), $metaData);

        unset($metaData['cryptapi_history'], $metaData['cryptapi_expired']);

        $this->context->smarty->assign([
            'meta_data' => $metaData,
            'history' => $history,
            'expired' => $expired,
        ]);

        return $this->display(__FILE__, 'views/templates/admin/payment_tab_content.tpl');
    }

    public function hookDisplayAdminOrderTabOrder($params)
    {
        if (version_compare(_PS_VERSION_, '1.7.7.4', '>=')) {
            $order = new Order($params['id_order']);
        } else {
            $order = $params['order'];
        }

        if ($order->module != 'cryptapi') {
            return;
        }

        return $this->display(__FILE__, 'views/templates/admin/payment_tab.tpl');
    }

    public function hookDisplayAdminOrderTabLink($params)
    {
        return $this->hookDisplayAdminOrderTabOrder($params);
    }
}

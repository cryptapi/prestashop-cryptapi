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
class CryptAPISuccessModuleFrontController extends ModuleFrontController
{
    public function postProcess()
    {
        $orderId = (int) $_REQUEST['order_id'];
        $providedKey = isset($_REQUEST['key']) ? (string) $_REQUEST['key'] : '';

        $order = new Order($orderId);

        if (!cryptapi::authorizeOrderAccess($order, $providedKey)) {
            header('HTTP/1.1 403 Forbidden');
            exit($this->module->l('Order not found.', 'success', 'en'));
        }

        $responseJson = cryptapi::getPaymentResponse($orderId);
        $metaData = $responseJson !== null ? json_decode($responseJson, true) : null;
        if (!is_array($metaData)) {
            header('HTTP/1.1 404 Not Found');
            exit($this->module->l('Order not found.', 'success', 'en'));
        }

        $refresh_value_interval = (int) Configuration::get('cryptapi_refresh_value_interval');

        if (cryptapi::isWaitingForPayment($order->getCurrentState(), $metaData)
            && cryptapi::syncOrderTotal($metaData, $order->total_paid, false)) {
            cryptapi::refreshOrderValue($orderId, $refresh_value_interval);
            $responseJson = cryptapi::getPaymentResponse($orderId);
            $fresh = $responseJson !== null ? json_decode($responseJson, true) : null;
            if (is_array($fresh)) {
                $metaData = $fresh;
            }
        }

        $allowed_to_value = [
            'btc',
            'eth',
            'bch',
            'ltc',
            'miota',
            'xmr',
        ];

        $crypto_coin = (string) $metaData['cryptapi_currency'];
        $crypto_allowed_value = in_array($crypto_coin, $allowed_to_value, true);

        $conversion_timer = max(0, (int) $metaData['cryptapi_last_price_update'] + $refresh_value_interval - time());
        $cancel_timer = max(0, (int) cryptapi::paymentDeadline($metaData) - time());

        // The coin's full name for the heading; the ticker if the saved list lacks it.
        $coin_names = json_decode((string) Configuration::get('cryptapi_coins_cache'), true);
        $coin_name = isset($coin_names[$crypto_coin]) && is_string($coin_names[$crypto_coin])
            ? $coin_names[$crypto_coin]
            : strtoupper($crypto_coin);

        // Which QR codes to show, and which one first. Coins without amount
        // support only get the address code.
        $qr_code_setting = (string) Configuration::get('cryptapi_qrcode_setting');
        $show_qr_address = !$crypto_allowed_value || $qr_code_setting !== 'hide_without_amount';
        $show_qr_amount = $crypto_allowed_value && $qr_code_setting !== 'hide_amount';

        $color_scheme = (string) Configuration::get('cryptapi_color_scheme');

        // Older orders stored the minimum as a float.
        $min_tx = CryptAPIHelper::positive_amount(isset($metaData['cryptapi_min']) ? $metaData['cryptapi_min'] : null, 8);
        if ($min_tx !== null && strpos($min_tx, '.') !== false) {
            $min_tx = rtrim(rtrim($min_tx, '0'), '.');
        }

        $this->context->smarty->assign([
            'color_scheme' => in_array($color_scheme, ['dark', 'auto'], true) ? $color_scheme : 'light',
            'currency_code' => strtoupper(cryptapi::orderCurrencyCode($order)),
            'total' => CryptAPIHelper::sig_fig($metaData['cryptapi_total_fiat'], 2),
            'qr_size' => (int) Configuration::get('cryptapi_qrcode_size') ?: 300,
            'show_branding' => (string) Configuration::get('cryptapi_show_branding') !== '0',
            'address_in' => $metaData['cryptapi_address'],
            'crypto_value' => $metaData['cryptapi_total'],
            'crypto_coin' => strtoupper($crypto_coin),
            'coin_name' => $coin_name,
            'qr_code_img_value' => $metaData['cryptapi_qr_code_value'],
            'qr_code_img' => $metaData['cryptapi_qr_code'],
            'show_qr_address' => $show_qr_address,
            'show_qr_amount' => $show_qr_amount,
            'show_qr_tabs' => !$crypto_allowed_value || ($show_qr_address && $show_qr_amount),
            'qr_active' => $show_qr_amount && (!$show_qr_address || $qr_code_setting === 'amount') ? 'amount' : 'address',
            'show_payment_prompt' => cryptapi::isWaitingForPayment($order->getCurrentState(), $metaData),
            'module_dir' => Media::getMediaPath(_PS_MODULE_DIR_ . 'cryptapi/'),
            'conversion_timer' => $conversion_timer,
            'conversion_timer_text' => gmdate($conversion_timer >= 3600 ? 'H:i:s' : 'i:s', $conversion_timer),
            'cancel_timer' => $cancel_timer,
            'cancel_timer_text' => sprintf('%02d:%02d', intdiv($cancel_timer, 3600), intdiv($cancel_timer % 3600, 60)),
            'min_tx' => $min_tx !== null ? $min_tx . ' ' . strtoupper($crypto_coin) : '',
            'refresh_value_interval' => $refresh_value_interval,
            'order_cancelation_timeout' => cryptapi::paymentDeadline($metaData) === null ? 0 : 1,
        ]);

        $this->setTemplate('module:cryptapi/views/templates/front/payment_success.tpl');
    }

    public function setMedia()
    {
        $order_id = (int) $_REQUEST['order_id'];
        $providedKey = isset($_REQUEST['key']) ? (string) $_REQUEST['key'] : '';

        $order = new Order($order_id);
        if (cryptapi::authorizeOrderAccess($order, $providedKey)) {
            Media::addJsDef([
                'cryptapi_status_url' => $this->context->link->getModuleLink('cryptapi', 'state', [
                    'order_id' => $order_id,
                    'key' => (string) $order->secure_key,
                ]),
            ]);
        }

        // 'version' busts browser caches on PrestaShop 8 and later; 1.7 ignores it.
        $this->context->controller->registerStylesheet(
            'cryptapi',
            'modules/' . $this->module->name . '/views/css/cryptapi_payment.css',
            [
                'position' => 'top',
                'priority' => 150,
                'version' => $this->module->version,
            ]
        );

        $this->context->controller->registerJavascript(
            'cryptapi',
            'modules/' . $this->module->name . '/views/js/cryptapi_payment.js',
            [
                'position' => 'bottom',
                'priority' => 150,
                'version' => $this->module->version,
            ]
        );

        return parent::setMedia();
    }
}

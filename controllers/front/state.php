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
class CryptAPIStateModuleFrontController extends ModuleFrontController
{
    public function initContent()
    {
        require_once _PS_MODULE_DIR_ . 'cryptapi/lib/CryptAPIHelper.php';

        if (empty($_REQUEST['order_id'])) {
            exit($this->module->l('Order not found.', 'error', 'en'));
        }

        $orderId = (int) $_REQUEST['order_id'];
        $providedKey = isset($_REQUEST['key']) ? (string) $_REQUEST['key'] : '';

        $order = new Order($orderId);

        if (!cryptapi::authorizeOrderAccess($order, $providedKey)) {
            header('HTTP/1.1 403 Forbidden');
            exit($this->module->l('Order not found.', 'error', 'en'));
        }

        $responseJson = cryptapi::getPaymentResponse($orderId);
        $metaData = $responseJson !== null ? json_decode($responseJson, true) : null;
        if (!is_array($metaData)) {
            header('HTTP/1.1 404 Not Found');
            exit($this->module->l('Order not found.', 'error', 'en'));
        }
        $paid = cryptapi::isOrderPaid($order) ? 1 : 0;
        $counterCalc = (int) $metaData['cryptapi_last_price_update'] + (int) Configuration::get('cryptapi_refresh_value_interval') - time();

        // Also when the time to pay runs out or the order total changed:
        // the page stops checking after expiry, and a total change shouldn't
        // wait for the next price update.
        $waiting = cryptapi::isWaitingForPayment($order->getCurrentState(), $metaData);
        $expired = $waiting && cryptapi::isExpired($metaData);
        $totalChanged = $waiting && cryptapi::syncOrderTotal($metaData, $order->total_paid, false);

        if ((($counterCalc < 0 || $totalChanged) && !$paid) || $expired) {
            cryptapi::processOrderTick([
                'id_order' => $order->id,
                'total_paid' => $order->total_paid,
                'current_state' => $order->getCurrentState(),
            ]);

            // The tick may have updated the total, QR code, or interval.
            $fresh = json_decode((string) cryptapi::getPaymentResponse($orderId), true);
            if (is_array($fresh)) {
                $metaData = $fresh;
                if (isset($fresh['cryptapi_last_price_update'])) {
                    $counterCalc = (int) $fresh['cryptapi_last_price_update'] + (int) Configuration::get('cryptapi_refresh_value_interval') - time();
                }
            }
        }

        // Settle an order whose confirmed payments already cover the total, and
        // answer with its current state (the tick above may have settled it).
        if (!$paid) {
            cryptapi::settleIfCovered($orderId);
            Cache::clean('objectmodel_Order_' . $orderId . '_*');
            $order = new Order($orderId);
            $paid = cryptapi::isOrderPaid($order) ? 1 : 0;
        }

        $historyDb = isset($metaData['cryptapi_history']) ? $metaData['cryptapi_history'] : [];

        $showMinFee = 0;

        $calc = cryptapi::calcOrder($historyDb, $metaData['cryptapi_total'], $metaData['cryptapi_total_fiat']);

        $alreadyPaid = $calc['already_paid'];
        $alreadyPaidFiat = CryptAPIHelper::sig_fig($calc['already_paid_fiat'], 2);

        // Older orders stored the minimum as a float, which comes back as
        // "8.0E-5" below 0.0001 and made bccomp() below throw on every poll.
        $min_tx = CryptAPIHelper::positive_amount(isset($metaData['cryptapi_min']) ? $metaData['cryptapi_min'] : null, 8);
        if ($min_tx === null) {
            $min_tx = '0';
        }

        $remainingPending = $calc['remaining_pending'];
        $remainingFiat = CryptAPIHelper::sig_fig($calc['remaining_fiat'], 2);

        $cryptapiPending = 0;

        // Only with a payment on record: an empty or zero total alone made the
        // page show "payment detected".
        // Payments that came after the time limit don't count here.
        $due = cryptapi::calcInTime($metaData, $metaData['cryptapi_total']);
        if (bccomp($due['remaining_pending'], '0', 8) <= 0 && !$paid && !empty($historyDb)) {
            $cryptapiPending = 1;
        }

        if (bccomp($remainingPending, $min_tx, 8) <= 0 && bccomp($remainingPending, '0', 8) > 0) {
            $remainingPending = $min_tx;
            $showMinFee = 1;
        }

        if ($paid) {
            $remainingFiat = '0';
            $remainingPending = '0';
        }

        // Fiat amounts are in the order's currency, not the shop's default one.
        $currencyCode = strtoupper(cryptapi::orderCurrencyCode($order));

        $params = [
            'is_paid' => $paid,
            'is_pending' => $cryptapiPending,
            // The "complete your payment" line shows only while the order waits for payment.
            'prompt_order_eligible' => cryptapi::isWaitingForPayment($order->getCurrentState(), $metaData) && (float) $metaData['cryptapi_total_fiat'] > 0,
            'qr_code_value' => $metaData['cryptapi_qr_code_value'],
            'cancelled' => (int) $order->getCurrentOrderState()->id === (int) Configuration::get('PS_OS_CANCELED') ? 1 : 0,
            'expired' => cryptapi::isWaitingForPayment($order->getCurrentState(), $metaData) && cryptapi::isExpired($metaData) ? 1 : 0,
            'expired_message' => $this->module->l('The time to pay for this order has run out. Please don\'t send any more payments. If you already sent one, please contact the store.', 'state', 'en'),
            'coin' => strtoupper($metaData['cryptapi_currency']),
            'show_min_fee' => $showMinFee,
            'order_history' => $historyDb,
            'counter' => (string) max(0, $counterCalc),
            'crypto_total' => (string) $metaData['cryptapi_total'],
            'already_paid' => $alreadyPaid,
            'remaining' => $remainingPending,
            'fiat_remaining' => $remainingFiat . ' ' . $currencyCode,
            'already_paid_fiat' => $alreadyPaidFiat,
            'fiat_symbol_left' => '',
            'fiat_symbol_right' => ' ' . $currencyCode,
        ];

        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        exit(json_encode($params));
    }
}

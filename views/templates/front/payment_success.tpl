{*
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
*}
{extends "$layout"}
{block name="content"}
    <div id="ca_payment_section" class="ca_payment-panel {$color_scheme}">
        <div class="ca_payment_details">
            <div class="ca_payment_notification ca_status_offline" role="status" style="display: none;">
                {l s='We can\'t check your payment status right now. If you have already paid, your payment will still be recorded. Keep this page open or refresh it in a moment.' mod='cryptapi'}
            </div>
            <div class="ca_payments_wrapper">
                {if $show_payment_prompt}
                    <p class="ca_payment_prompt" hidden>{l s='Please complete your payment using the details below.' mod='cryptapi'}</p>
                {/if}
                <div class="ca_payments_main">
                    <div class="ca_details_box">
                        <div class="ca_details_heading">
                            <h2 class="ca_coin_heading">{$coin_name}</h2>
                            <div class="ca_loader" aria-hidden="true"></div>
                        </div>
                        <div class="ca_details_text">
                            <button type="button" class="ca_copy ca_details_copy" data-tocopy="{$crypto_value}">
                                <span><b class="ca_value">{$crypto_value}</b></span>
                                <span class="ca_ticker"><b>{$crypto_coin}</b></span>
                                <span class="ca_copy_affordance" aria-hidden="true">
                                    <svg class="ca_icon_svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <g class="ca_copy_glyph">
                                            <rect width="14" height="14" x="8" y="8" rx="2" ry="2"/>
                                            <path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>
                                        </g>
                                        <path class="ca_check_glyph" d="M4 12l5 5L20 6" pathLength="1" opacity="0"/>
                                    </svg>
                                </span>
                                <span class="ca_tooltip ca_copy_icon_tooltip tip">{l s='COPY' mod='cryptapi'}</span>
                                <span class="ca_tooltip ca_copy_icon_tooltip success" role="status" style="display: none">{l s='COPIED!' mod='cryptapi'}</span>
                            </button>
                            <div class="ca_fiat_equiv">&#8776; <span class="ca_fiat_total">{$total} {$currency_code}</span></div>
                        </div>
                        <div class="ca_payment_notification ca_notification_payment_received" style="display: none;">
                            {l s='So far you sent' mod='cryptapi'}
                            <strong><span class="ca_notification_amount"></span></strong>.
                            {l s='Please send a new payment to complete the order, as requested above' mod='cryptapi'}.
                        </div>
                        <div class="ca_payment_notification ca_notification_remaining" style="display: none">
                            <strong>{l s='Notice' mod='cryptapi'}</strong>: {l s='For technical reasons, the minimum amount for each transaction is %1s, so we adjusted the value by adding the remaining to it.' mod='cryptapi' sprintf=[$min_tx]}
                        </div>
                        <div class="ca_address_section">
                            <div class="ca_address_label">{l s='ADDRESS' mod='cryptapi'}</div>
                            <div class="ca_details_input">
                                <span class="ca_address_value">{$address_in}</span>
                                <button type="button" class="ca_copy ca_copy_icon" aria-label="{l s='COPY' mod='cryptapi'}" data-tocopy="{$address_in}">
                                    <svg class="ca_icon_svg" aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <g class="ca_copy_glyph">
                                            <rect width="14" height="14" x="8" y="8" rx="2" ry="2"/>
                                            <path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>
                                        </g>
                                        <path class="ca_check_glyph" d="M4 12l5 5L20 6" pathLength="1" opacity="0"/>
                                    </svg>
                                    <span class="ca_tooltip ca_copy_icon_tooltip tip">{l s='COPY' mod='cryptapi'}</span>
                                    <span class="ca_tooltip ca_copy_icon_tooltip success" role="status" style="display: none">{l s='COPIED!' mod='cryptapi'}</span>
                                </button>
                            </div>
                        </div>
                        {if $min_tx}
                            <div class="ca_min_amount">
                                {l s='Minimum amount per transaction:' mod='cryptapi'} <strong>{$min_tx}</strong>
                            </div>
                        {/if}
                        {if $refresh_value_interval != 0}
                            <div class="ca_time_refresh">
                                {l s='The %1s conversion rate will be adjusted in' mod='cryptapi' sprintf=[$crypto_coin]}
                                <span class="ca_time_seconds_count" data-soon="{l s='a moment' mod='cryptapi'}" data-seconds="{$conversion_timer}">{$conversion_timer_text}</span>
                            </div>
                        {/if}
                        {if $order_cancelation_timeout != 0}
                            <span class="ca_notification_cancel" data-text="{l s='Order will be cancelled in less than a minute.' mod='cryptapi'}">
                                {l s='This order will be valid for' mod='cryptapi'} <strong><span class="ca_cancel_timer" data-timestamp="{$cancel_timer}">{$cancel_timer_text}</span></strong>
                            </span>
                        {/if}
                        <div class="ca_send_warning">
                            {l s='Note: If using an exchange please add the exchange fee to the sent amount. Exchanges usually deduct the fee from the sent amount.' mod='cryptapi'}
                        </div>
                    </div>

                    <div class="ca_qr_column" style="--ca-qr-size: {$qr_size}px;">
                        <div class="ca_qrcode_wrapper" style="--ca-qr-size: {$qr_size}px;">
                            <div class="inner-wrapper">
                                <figure>
                                    <div class="ca_qrcode_frame">
                                        {if $show_qr_address}
                                            <img class="ca_qrcode no_value"{if $qr_active != 'address'} style="display:none;"{/if}
                                                 src="data:image/png;base64,{$qr_code_img}" alt="{l s='QR Code without value' mod='cryptapi'}"/>
                                        {/if}
                                        {if $show_qr_amount}
                                            <img class="ca_qrcode value"{if $qr_active != 'amount'} style="display:none;"{/if}
                                                 src="data:image/png;base64,{$qr_code_img_value}" alt="{l s='QR Code with value' mod='cryptapi'}"/>
                                        {/if}
                                    </div>
                                </figure>
                                {if $show_qr_tabs}
                                    <div class="ca_qrcode_buttons">
                                        {if $show_qr_address}
                                            <button type="button" class="ca_qrcode_btn no_value{if $qr_active == 'address'} active{/if}"
                                                    aria-pressed="{if $qr_active == 'address'}true{else}false{/if}"
                                                    aria-label="{l s='Show QR Code without value' mod='cryptapi'}">
                                                {l s='ADDRESS' mod='cryptapi'}
                                            </button>
                                        {/if}
                                        {if $show_qr_amount}
                                            <button type="button" class="ca_qrcode_btn value{if $qr_active == 'amount'} active{/if}"
                                                    aria-pressed="{if $qr_active == 'amount'}true{else}false{/if}"
                                                    aria-label="{l s='Show QR Code with value' mod='cryptapi'}">
                                                {l s='WITH AMOUNT' mod='cryptapi'}
                                            </button>
                                        {/if}
                                    </div>
                                {/if}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="ca_payment_processing" style="display: none;">
                <div class="ca_payment_processing_icon">
                    <div class="ca_loader_payment_processing"></div>
                </div>
                <h2>{l s='Your payment is being processed!' mod='cryptapi'}</h2>
                <h5>{l s='Processing can take some time depending on the blockchain.' mod='cryptapi'}</h5>
            </div>
            <div class="ca_payment_confirmed" style="display: none;">
                <div class="ca_payment_confirmed_icon">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512">
                        <path fill="#66BB6A"
                              d="M504 256c0 136.967-111.033 248-248 248S8 392.967 8 256 119.033 8 256 8s248 111.033 248 248zM227.314 387.314l184-184c6.248-6.248 6.248-16.379 0-22.627l-22.627-22.627c-6.248-6.249-16.379-6.249-22.628 0L216 308.118l-70.059-70.059c-6.248-6.248-16.379-6.248-22.628 0l-22.627 22.627c-6.248 6.248-6.248 16.379 0 22.627l104 104c6.249 6.249 16.379 6.249 22.628.001z"></path>
                    </svg>
                </div>
                <h2>{l s='Your payment has been confirmed!' mod='cryptapi'}</h2>
            </div>
            <div class="ca_payment_cancelled" style="display: none;">
                <div class="ca_payment_cancelled_icon">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512">
                        <path fill="#c62828"
                              d="M504 256c0 136.997-111.043 248-248 248S8 392.997 8 256C8 119.083 119.043 8 256 8s248 111.083 248 248zm-248 50c-25.405 0-46 20.595-46 46s20.595 46 46 46 46-20.595 46-46-20.595-46-46-46zm-43.673-165.346l7.418 136c.347 6.364 5.609 11.346 11.982 11.346h48.546c6.373 0 11.635-4.982 11.982-11.346l7.418-136c.375-6.874-5.098-12.654-11.982-12.654h-63.383c-6.884 0-12.356 5.78-11.981 12.654z"></path>
                    </svg>
                </div>
                <h2>{l s='Order has been cancelled due to lack of payment. Please don\'t send any payment to the address.' mod='cryptapi'}</h2>
            </div>
            <div class="ca_history" style="display: none;">
                <table class="ca_history_fill">
                    <tr class="ca_history_header">
                        <th><strong>{l s='Time' mod='cryptapi'}</strong></th>
                        <th><strong>{l s='Value Paid' mod='cryptapi'}</strong></th>
                        <th><strong>{l s='FIAT Value' mod='cryptapi'}</strong></th>
                    </tr>
                </table>
            </div>
            <div class="ca_progress">
                <div class="ca_progress_icon waiting_payment done">
                    <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="9"/>
                        <path d="M12 7v5l3 2"/>
                    </svg>
                    <p>{l s='Waiting for payment' mod='cryptapi'}</p>
                </div>
                <div class="ca_progress_icon waiting_network">
                    <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="5" r="2.5"/>
                        <circle cx="5.5" cy="18" r="2.5"/>
                        <circle cx="18.5" cy="18" r="2.5"/>
                        <path d="M10.9 7.2 6.6 15.8M13.1 7.2l4.3 8.6M8 18h8"/>
                    </svg>
                    <p>{l s='Waiting for network confirmation' mod='cryptapi'}</p>
                </div>
                <div class="ca_progress_icon payment_done">
                    <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M5 12.5 9.5 17 19 7.5"/>
                    </svg>
                    <p>{l s='Payment confirmed' mod='cryptapi'}</p>
                </div>
            </div>
            {if $show_branding}
                <div class="ca_branding">
                    <a href="https://cryptapi.io/" target="_blank" rel="noopener noreferrer">
                        <span>Powered by</span>
                        <img width="94" class="img-fluid" src="{$module_dir}views/img/200_logo_ca.png" alt="CryptAPI"/>
                    </a>
                </div>
            {/if}
        </div>
    </div>
{/block}

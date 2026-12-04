<?php

namespace App\Carriers;

/**
 * Starting data for the carrier records, from the carriers' API documents (docs/carrier-structure.md). Used once by
 * `carriers:setup`; after that the records are edited on the staff site.
 */
final class CarrierCatalog
{
    public static function carriers(): array
    {
        return [
            'pwg' => [
                'name' => 'PWG', 'kind' => 'mvna', 'networks' => ['tmo'], 'handled_by' => 'telgoo5', 'status' => 'live',
                'environment' => 'live',
                'settings' => ['query_timeout' => 15, 'change_timeout' => 60, 'rate_per_second' => 5],
                'notes' => 'MVNA on the T-Mobile network, running on Telgoo5. XML API (PWG API doc 10/23/2023). 8 transactions/s per MVNO, shared with Telgoo5 and the portal. BSS lookups live since Dec 3 2026.',
                'environments' => [
                    'live' => ['base_url' => 'https://oss.vcarecorporation.com:22712/api/', 'credential_names' => 'SUPPLIER_PWG_CLEC_ID, _USERNAME, _TOKEN, _PIN (.env)', 'ip_registered' => true, 'verify_tls' => false, 'notes' => 'Certificate does not verify; accepted (owner, Dec 3 2026): PWG only accepts the registered IP.'],
                ],
                'functions' => [
                    'sim_status' => ['QuerySIM', true], 'device_check' => ['QueryDevice'], 'coverage' => ['GetCoverage, GetCoverage2'],
                    'line_details' => ['GetServiceInfo', true], 'usage' => ['GetServiceInfoOnlyOcs, QueryUsage'],
                    'activate' => ['Activate'], 'esim_profile' => ['GetESIMProfile'], 'renew_plan' => ['Purchase a Plan, Cancel Purchase'], 'billing_code' => ['ChangeBillingCode'],
                    'change_plan' => ['ChangePlan'], 'features' => ['AddWFC'], 'adjust_balance' => ['AdjustBalance'],
                    'suspend' => ['WirelessHotline'], 'restore' => ['RemoveHotline'], 'deactivate' => ['Disconnect'],
                    'reactivate' => ['Reconnect'], 'change_sim' => ['SwapESN'], 'change_imei' => ['DeviceSwapNotification'],
                    'change_number' => ['SwapMDN'], 'e911' => ['Update E911 Address, Add WFC'],
                    'port_in' => ['ValidatePort, ActivatePortIn, QueryPortInStatus, ModifyPortIn, CancelPortIn, PortinWithChangeMSISDN'],
                    'port_out' => ['ValidatePortOutEligibility, Partner Portout Validation'],
                    'family_lines' => ['Add / Remove Line Parent and Child'], 'voicemail' => ['Voicemail Password Reset, Change Voicemail Language'],
                    'network_tools' => ['QueryHLR, CancelDeviceLocation'], 'plan_list' => ['(onboarding profile)'],
                ],
            ],
            '321' => [
                'name' => '321 Communications', 'kind' => 'mvna', 'networks' => ['tmo'], 'handled_by' => 'bss', 'status' => 'onboarding',
                'environment' => 'live',
                'settings' => ['query_timeout' => 20, 'change_timeout' => 60, 'rate_per_second' => 5],
                'notes' => 'MVNA on the T-Mobile network with its own BSS. JSON REST /api/tmo/v1 (321 API v1, OpenAPI 3.0.1). Questions open: docs/321-checklist.md.',
                'environments' => [
                    'live' => ['base_url' => 'https://prodapitmo.321communications.com', 'credential_names' => 'SUPPLIER_321_CLIENT_ID, SUPPLIER_321_API_KEY (.env)', 'ip_registered' => false, 'verify_tls' => true, 'notes' => 'No sandbox known yet.'],
                ],
                'functions' => [
                    'sim_status' => ['QuerySIM'], 'device_check' => ['QueryDevice, QueryIMEI, QueryDeviceUnlockStatus'],
                    'coverage' => ['CheckNetworkCoverage'], 'line_details' => ['SubscriberInquiry'], 'usage' => ['QuerySubscriberUsage, QueryPoolUsage'],
                    'activate' => ['ActivateSubscriber, ActivateSubscriberWithAddress'], 'esim_profile' => ['QueryeSIMProfileStatus'],
                    'renew_plan' => [null, false, false, 'Renewal model to confirm with 321'], 'change_plan' => ['Products (ReplaceProduct)'],
                    'features' => ['Products (Add / Remove), QueryProducts'], 'adjust_balance' => ['AdjustBalance'],
                    'suspend' => ['SuspendSubscriber'], 'restore' => ['RestoreSubscriber'], 'deactivate' => ['DeActivateSubscriber'],
                    'reactivate' => ['ReActivateSubscriber'], 'change_sim' => ['ChangeSIM'], 'change_imei' => ['ChangeIMEI'],
                    'change_number' => ['ChangeMSISDN'], 'e911' => ['UpdateE911Address, ProductsWithAddressUpdate'],
                    'address_validation' => ['ValidateAddress'],
                    'port_in' => ['CheckPortInEligibility, CreatePortIn, CreatePortInByPlanSOC, QueryPortInStatus, UpdatePortIn, CancelPortIn'],
                    'port_out' => ['PortOutValidation, PortOutDeactivation'], 'family_lines' => ['QueryPoolUsage (pool model to confirm)'],
                    'voicemail' => ['ResetVMPassword'], 'sms' => ['SendSMS'], 'network_tools' => ['CancelDeviceLocation, QueryNetwork'],
                    'plan_list' => ['QueryPhonePlans, GetActivePlanSOC'],
                ],
            ],
            'bc' => [
                'name' => 'BlueConnects', 'kind' => 'mvna', 'networks' => ['att'], 'handled_by' => 'telgoo5', 'status' => 'planned',
                'environment' => 'live',
                'settings' => ['rate_per_second' => 5],
                'notes' => 'MVNA on the AT&T network, running on Telgoo5. JSON API guide v2.3. 8 transactions/s per IP. Activation result is async (returnUrl); sends port-out, port-out deactivation, device change and threshold notifications.',
                'environments' => [
                    'live' => ['base_url' => null, 'credential_names' => 'not set up', 'ip_registered' => false, 'verify_tls' => true, 'notes' => 'Reached through Telgoo5 ECO today.'],
                ],
                'functions' => [
                    'sim_status' => ['validateSIM'], 'device_check' => ['validateDevice'], 'coverage' => ['getCoverageInfo'],
                    'line_details' => ['subscriberInquiry'], 'activate' => ['activateNewSubscriber', false, true],
                    'esim_profile' => ['getESIM, getRSPESIM, eSIMProfiles, eSimDeviceDetails, resendOTAProfile'],
                    'renew_plan' => ['purchasePlan, updateAirtimeExpiry'], 'change_plan' => ['changePlan, changeBillingCode'],
                    'features' => ['updateServicePackage'], 'suspend' => ['suspendSubscriber, suspendService'],
                    'restore' => ['restoreSubscriber, restoreService'], 'deactivate' => ['deactivateSubscriber'],
                    'reactivate' => ['reactivateSubscriber'], 'change_sim' => ['swapSIM'], 'change_imei' => ['swapIMEI'],
                    'change_number' => ['swapMSISDN'],
                    'port_in' => ['validatePortIn, portIn, queryPortIn, updatePort, cancelPortIn, inquirePort'],
                    'port_out' => ['portOut + notifications'], 'voicemail' => ['resetVoicemailPassword'], 'sms' => ['sendSMS'],
                    'network_tools' => ['confirmHLRRegistration, netIPInquiry'], 'plan_list' => ['getVendorPlans, getBillingCode'],
                ],
            ],
        ];
    }
}

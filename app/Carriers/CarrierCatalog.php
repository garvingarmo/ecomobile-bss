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
                    'suspend' => ['Hotline'], 'restore' => ['RemoveHotline'], 'deactivate' => ['Disconnect'],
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
            'apex' => [
                'name' => 'AT&T APEX', 'kind' => 'direct', 'networks' => ['att'], 'handled_by' => 'bss', 'status' => 'onboarding',
                'environment' => 'uat',
                'settings' => ['query_timeout' => 20, 'change_timeout' => 60, 'rate_per_second' => 5],
                'notes' => 'AT&T Partner Exchange (APEX): AT&T Mobility business postpaid APIs, direct with AT&T, separate from BlueConnects. JSON REST, one API per function, OAuth 2.0 client credentials (JWT bearer). Reached only over a VPN or dedicated line. No prepaid concept: the BSS keeps the plan period (decision 43). Many changes are asynchronous (request ID, then poll). Study: docs/apex-api.md; questions: docs/apex-checklist.md.',
                'environments' => [
                    'uat' => ['base_url' => 'https://uat-att-<api>-eapi.nprd-gw.cloud.att.com/api/v1', 'credential_names' => 'SUPPLIER_APEX_CLIENT_ID, _CLIENT_SECRET, _SCOPE, _FAN (.env)', 'ip_registered' => false, 'verify_tls' => true, 'notes' => 'One base URL per API (docs/apex-api.md 2.2). VPN or dedicated line needed. Token: login.microsoftonline.com (client credentials).'],
                    'live' => ['base_url' => 'https://att-<api>-eapi.gw.cloud.att.com/api/v1', 'credential_names' => 'SUPPLIER_APEX_CLIENT_ID, _CLIENT_SECRET, _SCOPE, _FAN (.env)', 'ip_registered' => false, 'verify_tls' => true, 'notes' => 'Production. Same VPN; credentials per environment.'],
                ],
                'functions' => [
                    'line_details' => ['linedetails-subscriber-number, linedetails-sim, linedetails-imei, subscriber-list'],
                    'activate' => ['service-activation (async: poll by id)'],
                    'esim_profile' => ['resend-ota-profile (no QR or activation code in the specs)'],
                    'renew_plan' => [null, false, false, 'No purchase or renewal: the BSS keeps the plan period (decision 43)'],
                    'change_plan' => ['rate-plan-change (async)'], 'billing_code' => ['rate-plan-change (the rate plan code is the billing; to confirm)'],
                    'features' => ['rate-plan-change featureCodes add / remove'],
                    'suspend' => ['status-change mode S (no hotline in the specs)'], 'restore' => ['status-change mode R'],
                    'deactivate' => ['status-change mode C'], 'reactivate' => ['status-change mode M (within 60 days of cancel)'],
                    'change_sim' => ['line-config/device-change'], 'change_imei' => ['line-config/device-change'],
                    'change_number' => ['number-change (by ZIP, area code / exchange, or line)'],
                    'e911' => [null, false, false, 'No E911 address call in the specs: question for AT&T (WCAL feature, place-of-use address)'],
                    'port_in' => ['port-eligibility, create-port, update-port, cancel-port, inquire-port'],
                    'family_lines' => ['line-config/ban-move (lines share a BAN; no pool API)'],
                    'voicemail' => ['line-config/reset-voicemail'],
                ],
            ],
            'telispire' => [
                'name' => 'Telispire', 'kind' => 'mvna', 'networks' => ['vzw'], 'handled_by' => 'bss', 'status' => 'onboarding',
                'environment' => 'live',
                'settings' => ['query_timeout' => 20, 'change_timeout' => 60, 'rate_per_second' => 5],
                'notes' => 'Aggregator on the Verizon network (owner, Dec 6 2026). SOAP web service (MdnServices), username and password in every request. Prepaid (Telispire keeps the clock) or Gateway / VBOS (we do): to confirm. Study: docs/telispire-api.md.',
                'environments' => [
                    'live' => ['base_url' => 'https://wirelessprovisioning.com/desktopmodules/telispire.webservices/mdnservices.asmx', 'credential_names' => 'SUPPLIER_TELISPIRE_USERNAME, _PASSWORD (Settings > Integrations or .env)', 'ip_registered' => false, 'verify_tls' => true, 'notes' => 'No test system seen: question for Telispire.'],
                ],
                'functions' => [
                    'sim_status' => ['Verizon_ValidateICC'], 'device_check' => ['Verizon_ValidateDevice, Verizon_ValidateByod'], 'coverage' => ['VerizonCoverage_Check'],
                    'line_details' => ['Verizon_LineInquiry, GetWirelessByMDN, Verizon_GetMDNAndPackages'], 'usage' => ['GetBalance_3, GetUsageSummary, CallRecords_List'],
                    'activate' => ['VerizonPrepaid_Activate_Async2 or VerizonGateway_Activate (to confirm)'],
                    'renew_plan' => ['Replenish_NoPin2 (prepaid account only; to confirm)'], 'change_plan' => ['ChangePackageOnMDN, VerizonPrepaid_ChangeMode'],
                    'features' => ['VerizonPrepaid_AddFeatures, VerizonPrepaid_RemoveFeatures, Verizon_SwapFeatures'],
                    'suspend' => ['Verizon_Hotline, SuspendMDN'], 'restore' => ['RestoreMDN (hotline removal: to confirm)'], 'deactivate' => ['DisconnectMDN'],
                    'reactivate' => ['ReconnectMDN'], 'change_sim' => ['ICCSwap_Async, ESNSwap_ICC'], 'change_imei' => ['ESNSwap_ICC'],
                    'change_number' => ['VerizonMDNSwap_Async'], 'e911' => ['Verizon_SaveWifiAddress (+ Wi-Fi Calling feature code: to confirm)'],
                    'port_in' => ['Verizon_SubmitPortValidation, VerizonPort_ActivatePrepaid_Async3, Verizon_PortInInquiry, Verizon_CancelPortIn'],
                    'voicemail' => ['Verizon_ResetVMPassword'],
                ],
            ],
        ];
    }
}

<?php
namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\MetaIntegration;
use App\Models\MetaLeadLog;
use App\Models\Lead;
use App\Models\LeadValue;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Services\AdvertiserLeadDeliveryService;
use Throwable;

class MetaLeadWebhookController extends Controller
{
    public function handle(Request $request)
    {
        if ($request->isMethod('get')) {
            return $this->verifyWebhook($request);
        }

        $rawBody = $request->getContent();
        $payload = json_decode($rawBody, true);
        Log::channel('meta_leads')->info('META WEBHOOK RECEIVED', [
            'received_at' => now()->toDateTimeString(),
            'ip' => $request->ip(),
            'payload' => $payload,
        ]);

        if (!is_array($payload) || !isset($payload['entry'])) {
            Log::warning('【entity-Meta¦canonical_name=Meta】 webhook: Invalid payload', ['body' => substr($rawBody, 0, 500)]);
            return response('Invalid payload', 400);
        }

        $hasFailure = false;

        foreach ($payload['entry'] as $entry) {
            $pageId = isset($entry['id']) ? (string) $entry['id'] : '';
            if (empty($entry['changes']) || !is_array($entry['changes'])) continue;

            foreach ($entry['changes'] as $change) {
                if (!isset($change['field']) || $change['field'] !== 'leadgen') continue;

                $value = isset($change['value']) && is_array($change['value']) ? $change['value'] : [];
                $leadId = isset($value['leadgen_id']) ? (string) $value['leadgen_id'] : '';
                $formId = isset($value['form_id']) ? (string) $value['form_id'] : '';
                $eventPageId = !empty($value['page_id']) ? (string) $value['page_id'] : $pageId;

                if ($leadId === '' || $eventPageId === '') {
                    Log::warning('【entity-Meta¦canonical_name=Meta】 webhook: missing leadgen_id or page_id.');
                    continue;
                }

                $integration = $this->findIntegration($eventPageId, $formId);

                if (!$integration) {
                    Log::warning('【entity-Meta¦canonical_name=Meta】 webhook: no active matching integration.', [
                        'page_id' => $eventPageId, 'form_id' => $formId, 'leadgen_id' => $leadId,
                    ]);
                    continue;
                }

                // Signature validation - only if app_secret is present after decryption
                $decryptedSecret = $integration->app_secret; // Model accessor se decrypt hoke ayega
                if ($decryptedSecret !== '') {
                    $signature = (string) $request->header('X-Hub-Signature-256', '');
                    $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $decryptedSecret);

                    if ($signature === '' || !hash_equals($expected, $signature)) {
                        Log::warning('【entity-Meta¦canonical_name=Meta】 webhook signature validation failed.', ['page_id' => $eventPageId]);
                        return response('Invalid signature', 403);
                    }
                }

                try {
                    $this->processLead($integration, $leadId, $eventPageId, $formId);
                } catch (Throwable $e) {
                    $hasFailure = true;
                    Log::channel('meta_leads')->error('META LEAD PROCESSING FAILED', [
                        'leadgen_id' => $leadId,
                        'page_id' => $eventPageId,
                        'form_id' => $formId ?? null,
                        'error' => $e->getMessage(),
                        'failed_at' => now()->toDateTimeString(),
                    ]);
                    $log = MetaLeadLog::where('meta_lead_id', $leadId)->first();
                    if ($log) {
                        $log->status = 'failed';
                        $log->error_message = substr($e->getMessage(), 0, 60000);
                        $log->save();
                    }
                }
            }
        }

        if ($hasFailure) {
            return response('Lead processing failed; retry delivery.', 500);
        }
        return response('EVENT_RECEIVED', 200);
    }

    private function verifyWebhook(Request $request)
    {
        $mode = $request->query('hub_mode') ?? $request->query('hub.mode') ?? $request->input('hub.mode');
        $token = $request->query('hub_verify_token') ?? $request->query('hub.verify_token') ?? $request->input('hub.verify_token');
        $challenge = $request->query('hub_challenge') ?? $request->query('hub.challenge') ?? $request->input('hub.challenge');

        if ($mode !== 'subscribe' || $token === null || $challenge === null) {
            return response('Forbidden', 403);
        }

        // 1. Hardcoded + ENV fallback - aapki requirement
        $envToken = env('META_VERIFY_TOKEN', 'GrossAdsLeadIntegration0099774567');
        if (hash_equals($envToken, (string) $token)) {
            return response((string) $challenge, 200)->header('Content-Type', 'text/plain');
        }

        // 2. DB check - Model accessor se decrypt hoke ayega
        try {
            $integrations = MetaIntegration::all();
            foreach ($integrations as $integration) {
                $decryptedVerify = $integration->verify_token;
                if ($decryptedVerify !== '' && hash_equals($decryptedVerify, (string) $token)) {
                    return response((string) $challenge, 200)->header('Content-Type', 'text/plain');
                }
            }
        } catch (Throwable $e) {
            Log::error('verifyWebhook DB error: '.$e->getMessage());
        }
        return response('Forbidden', 403);
    }

    // private function findIntegration($pageId, $formId)
    // {
    //     $integrations = MetaIntegration::where('page_id', $pageId)->where('status', true)->get();

    //     // Exact Form ID match
    //     foreach ($integrations as $integration) {
    //         if ($formId !== '' && $integration->form_id !== null && (string) $integration->form_id === (string) $formId) {
    //             return $integration;
    //         }
    //     }
    //     // Accept all forms (form_id = NULL)
    //     foreach ($integrations as $integration) {
    //         if (empty($integration->form_id)) {
    //             return $integration;
    //         }
    //     }
    //     return null;
    // }
    // private function findIntegration(?string $pageId, ?string $formId): ?MetaIntegration
    // {
    //     if (empty($pageId)) return null;

    //     // TEST MODE: Agar Meta 44444 bhejta hai to pehla active integration le lo
    //     if ($pageId === '444444444444' || $formId === '444444444444') {
    //         return MetaIntegration::where('status', true)->whereNotNull('page_id')->first();
    //     }

    //     // Normal logic
    //     $base = MetaIntegration::where('page_id', $pageId)->where('status', true);
    //     if ($formId !== null) {
    //         $exact = (clone $base)->where('form_id', $formId)->first();
    //         if ($exact) return $exact;
    //         $anyForm = (clone $base)->whereNull('form_id')->first();
    //         if ($anyForm) return $anyForm;
    //     }
    //     return $base->whereNull('form_id')->first();
    // }
    
    private function findIntegration(?string $pageId, ?string $formId): ?MetaIntegration
    {
        if (empty($pageId)) {
            return null;
        }

        // TEST MODE: Meta test IDs ke liye
        if ($pageId === '444444444444' || $formId === '444444444444') {
            return MetaIntegration::where('status', true)
                ->whereNotNull('page_id')
                ->first();
        }

        // STEP 1: Pehle exact Page ID + Form ID match karein
        if (!empty($formId)) {
            $exactMatch = MetaIntegration::where('page_id', $pageId)
                ->where('form_id', $formId)
                ->where('status', true)
                ->first();

            if ($exactMatch) {
                return $exactMatch;
            }
        }

        // STEP 2: Exact match nahi mila to sirf Page ID se check karein
        $pageMatch = MetaIntegration::where('page_id', $pageId)
            ->where('status', true)
            ->first();

        if ($pageMatch) {
            return $pageMatch;
        }

        // STEP 3: Koi active integration nahi mili
        return null;
    }


    private function processLead(MetaIntegration $integration, $metaLeadId, $pageId, $formId)
    {
        // --- TEST MODE: 44444 ke liye fake lead banao ---
        if ($metaLeadId === '444444444444' || $pageId === '444444444444') {
            $existingLog = MetaLeadLog::where('meta_lead_id', $metaLeadId)->first();
            if ($existingLog && $existingLog->status === 'processed') {
                return;
            }
            if (!$existingLog) {
                $existingLog = new MetaLeadLog();
                $existingLog->meta_lead_id = $metaLeadId;
                $existingLog->integration_id = $integration->id;
            }
            $existingLog->page_id = $pageId;
            $existingLog->form_id = $formId ?: null;
            $existingLog->status = 'processing';
            $existingLog->save();

            try {
                DB::transaction(function () use ($integration, $metaLeadId, $existingLog) {
                    $campaign = $integration->campaign;
                    $lead = Lead::where('lead_reference', 'META-' . $metaLeadId)->first();
                    if (!$lead) {
                        $lead = new Lead();
                        $lead->campaign_id = $integration->campaign_id;
                        $lead->publisher_id = $integration->publisher_id;
                        $lead->advertiser_id = $campaign ? $campaign->advertiser_id : 1;
                        $lead->lead_reference = 'META-' . $metaLeadId;
                        $lead->status = 'new';
                        $lead->source = 'meta_lead_ads_test';
                        $lead->user_agent = 'Meta Test Webhook 44444';
                        $lead->submitted_at = Carbon::now();
                        $lead->save();
                    }
                    $existingLog->lead_id = $lead->id;
                    $existingLog->status = 'processed';
                    $existingLog->save();
                });
                Log::channel('meta_leads')->info('META TEST LEAD CREATED', [
                    'meta_lead_id' => $metaLeadId,
                    'grossads_lead_id' => $lead->id ?? null,
                    'integration_id' => $integration->id,
                    'created_at' => now()->toDateTimeString(),
                ]);
            } catch (Throwable $e) {
                $existingLog->status = 'failed';
                $existingLog->error_message = $e->getMessage();
                $existingLog->save();
                throw $e;
            }
            return;
        }
        // --- TEST MODE END ---
        $existingLog = MetaLeadLog::where('meta_lead_id', $metaLeadId)->first();
        if ($existingLog && $existingLog->status === 'processed') return;

        if (!$existingLog) {
            $existingLog = new MetaLeadLog();
            $existingLog->integration_id = $integration->id;
            $existingLog->meta_lead_id = $metaLeadId;
        }
        $existingLog->page_id = $pageId;
        $existingLog->form_id = $formId ?: null;
        $existingLog->status = 'processing';
        $existingLog->error_message = null;
        $existingLog->save();

        try {
            $version = env('META_GRAPH_VERSION', 'v20.0'); // v26 ki jagah v20 stable
            $version = trim($version, '/');

            // --- AAPKI REQUIREMENT: Never Expired Token Handling ---
            // Model se decrypt hoke page_access_token ayega
            $pageToken = $integration->page_access_token; 
            // Agar page token me aapne System User Token (EAATm...) dala hai to bhi chalega
            // Fallback ke liye .env se System Token
            $systemToken = env('【entity-META_SYSTEM_USER_TOKEN¦canonical_name=Meta】', '');

            $tokensToTry = array_filter([$pageToken, $systemToken]); // Khali token hata do

            if (empty($tokensToTry)) {
                throw new \RuntimeException('No valid Page or System User token found in integration or .env');
            }

            $response = null;
            $lastError = '';
            foreach ($tokensToTry as $token) {
                $response = Http::timeout(25)->get(
                    'https://graph.facebook.com/' . $version . '/' . $metaLeadId,
                    [
                        'fields' => 'id,created_time,form_id,field_data,ad_id',
                        'access_token' => $token,
                    ]
                );
                if ($response->successful()) break;
                $lastError = $response->body();
            }

            if (!$response || !$response->successful()) {
                throw new \RuntimeException('【entity-Meta Graph API¦canonical_name=Meta】 failed: ' . $lastError);
            }

            $metaData = $response->json();
            // COMPLETE FACEBOOK LEAD RESPONSE LOG
            Log::channel('meta_leads')->info('META COMPLETE LEAD DATA RECEIVED', [
                'received_at' => now()->toDateTimeString(),

                'integration_id' => $integration->id,

                'page_id' => $pageId,
                'form_id' => $formId,
                'webhook_lead_id' => $metaLeadId,

                // Facebook se aane wali complete lead details
                'facebook_lead_data' => $metaData,
            ]);

            if (!is_array($metaData) || empty($metaData['id'])) {
                throw new \RuntimeException('【entity-Meta¦canonical_name=Meta】 API response did not contain a lead ID.');
            }

            $campaign = $integration->campaign;
            if (!$campaign) throw new \RuntimeException('Configured GrossAds campaign no longer exists.');

            $fieldData = [];
            foreach ((array) ($metaData['field_data'] ?? []) as $item) {
                if (!isset($item['name'])) continue;
                $fieldName = $this->normaliseKey($item['name']);
                $values = $item['values'] ?? [];
                $fieldData[$fieldName] = is_array($values) ? implode(', ', array_map('strval', $values)) : (string) $values;
            }

            //DB::transaction(function () use ($integration, $metaLeadId, $metaData, $fieldData, $campaign, $existingLog) {
            //DB::transaction(function () use ($integration, $metaLeadId, $metaData, $fieldData, $campaign, $existingLog, $formId) {
            //$lead = DB::transaction(function () use ($integration, $metaLeadId, $metaData, $fieldData, $campaign, $existingLog, $formId) {
            $lead = DB::transaction(function () use ($integration, $metaLeadId, $metaData, $fieldData, $campaign, $existingLog, $formId, $pageId) {
                $lead = Lead::where('lead_reference', '【entity-META¦canonical_name=Meta】-' . $metaLeadId)->first();
                if (!$lead) {
                    $lead = new Lead();
                    $lead->campaign_id = $campaign->id;
                    $lead->publisher_id = $integration->publisher_id;
                    $lead->advertiser_id = $campaign->advertiser_id;
                    $lead->lead_reference = 'META-' . $metaLeadId;
                    $lead->status = 'new';
                    $lead->source = 'meta_lead_ads';
                    $lead->user_agent = 'Meta Lead Ads Webhook';
                    $lead->submitted_at = !empty($metaData['created_time']) ? Carbon::parse($metaData['created_time']) : Carbon::now();
                    $lead->save();
                }
                // Check whether the incoming Form ID mismatches the configured Form ID
                $formMismatch = !empty($integration->form_id)
                    && (string) $integration->form_id !== (string) $formId;

                if ($formMismatch) {
                    $lead->is_junk = true;
                    $lead->junk_remark = 'Meta Form ID mismatch. Received Form ID: '
                        . ($formId ?: 'Not provided')
                        . ', Configured Form ID: '
                        . $integration->form_id;

                    $lead->save();

                    Log::channel('meta_leads')->warning('META LEAD MARKED AS JUNK - FORM ID MISMATCH', [
                        'meta_lead_id' => $metaLeadId,
                        'page_id' => $pageId,
                        'received_form_id' => $formId,
                        'configured_form_id' => $integration->form_id,
                        'grossads_lead_id' => $lead->id,
                    ]);
                }
                // $fields = $campaign->fields()->get();
                // foreach ($fields as $campaignField) {
                //     $candidateKeys = [
                //         $this->normaliseKey($campaignField->field_key),
                //         $this->normaliseKey($campaignField->field_name),
                //     ];
                //     $aliases = [
                //         'name' => ['fullname', 'full_name', 'name'], 'fullname' => ['fullname', 'full_name', 'name'],
                //         'email' => ['email', 'emailaddress'], 'phone' => ['phone', 'phonenumber', 'mobile', 'mobilephone'],
                //         'mobile' => ['mobile', 'phonenumber', 'phone', 'mobilephone'],
                //     ];
                //     foreach ($candidateKeys as $ck) { if (isset($aliases[$ck])) $candidateKeys = array_merge($candidateKeys, $aliases[$ck]); }
                //     $candidateKeys = array_unique($candidateKeys);
                //     $matchedValue = null; $found = false;
                //     foreach ($candidateKeys as $key) {
                //         if ($key !== '' && array_key_exists($key, $fieldData)) { $matchedValue = $fieldData[$key]; $found = true; break; }
                //     }
                //     if (!$found) continue;
                //     $leadValue = LeadValue::firstOrNew(['lead_id' => $lead->id, 'campaign_field_id' => $campaignField->id]);
                //     $leadValue->field_value = $matchedValue;
                //     $leadValue->save();
                // }
                // $existingLog->lead_id = $lead->id;
                // $existingLog->status = 'processed';
                // $existingLog->error_message = null;
                // $existingLog->save();
                $fields = $campaign->fields()->get();
                $matchedValues = [];

                foreach ($fields as $campaignField) {
                    $candidateKeys = [
                        $this->normaliseKey($campaignField->field_key),
                        $this->normaliseKey($campaignField->field_name),
                    ];

                    $aliases = [
                        'name' => ['fullname', 'full_name', 'name'],
                        'fullname' => ['fullname', 'full_name', 'name'],
                        'email' => ['email', 'emailaddress'],
                        'phone' => ['phone', 'phonenumber', 'mobile', 'mobilephone'],
                        'mobile' => ['mobile', 'phonenumber', 'phone', 'mobilephone'],
                    ];

                    foreach ($candidateKeys as $ck) {
                        if (isset($aliases[$ck])) {
                            $candidateKeys = array_merge($candidateKeys, $aliases[$ck]);
                        }
                    }

                    $candidateKeys = array_unique($candidateKeys);
                    $matchedValue = null;
                    $found = false;

                    foreach ($candidateKeys as $key) {
                        if ($key !== '' && array_key_exists($key, $fieldData)) {
                            $matchedValue = $fieldData[$key];
                            $found = true;
                            break;
                        }
                    }

                    if (!$found) {
                        continue;
                    }

                    $matchedValues[] = [
                        'campaign_field_id' => $campaignField->id,
                        'field_key' => $this->normaliseKey($campaignField->field_key),
                        'field_name' => $this->normaliseKey($campaignField->field_name),
                        'field_type' => strtolower((string) (
                            $campaignField->field_type ?? $campaignField->type ?? ''
                        )),
                        'value' => trim((string) $matchedValue),
                    ];

                    $leadValue = LeadValue::firstOrNew([
                        'lead_id' => $lead->id,
                        'campaign_field_id' => $campaignField->id,
                    ]);

                    $leadValue->field_value = $matchedValue;
                    $leadValue->save();
                }

                // Duplicate and junk detection + Form ID mismatch
                $this->applyMetaLeadQualityChecks(
                    $lead,
                    $campaign,
                    $matchedValues,
                    $formId,
                    $integration->form_id
                );

                $existingLog->lead_id = $lead->id;
                $existingLog->status = 'processed';
                $existingLog->error_message = null;
                $existingLog->save();
                return $lead;
            });
            // Forward Meta lead to advertiser after database transaction.
            try {
                app(AdvertiserLeadDeliveryService::class)
                    ->createDelivery($lead);

                Log::channel('meta_leads')->info('META ADVERTISER DELIVERY TRIGGERED', [
                    'lead_id' => $lead->id,
                    'campaign_id' => $lead->campaign_id,
                    'lead_status' => $lead->status,
                ]);

            } catch (Throwable $e) {

                Log::channel('meta_leads')->error('META ADVERTISER DELIVERY FAILED', [
                    'lead_id' => $lead->id,
                    'campaign_id' => $lead->campaign_id,
                    'error' => $e->getMessage(),
                ]);
            }
            Log::channel('meta_leads')->info('META LEAD SAVED SUCCESSFULLY', [
                'meta_lead_id' => $metaLeadId,
                'grossads_lead_id' => $lead->id ?? null,
                'campaign_id' => $campaign->id,
                'publisher_id' => $integration->publisher_id,
                'integration_id' => $integration->id,
                'status' => 'processed',
                'processed_at' => now()->toDateTimeString(),
            ]);
        } catch (Throwable $e) {
            $existingLog->status = 'failed';
            $existingLog->error_message = substr($e->getMessage(), 0, 60000);
            $existingLog->save();
            throw $e;
        }
    }

    private function normaliseKey($value)
    {
        return strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string) $value));
    }
        private function applyMetaLeadQualityChecks(Lead $lead,$campaign,array $matchedValues,$receivedFormId,$configuredFormId) {
        $junkReasons = [];

        // 1. Form ID mismatch
        if (
            !empty($configuredFormId) &&
            (string) $configuredFormId !== (string) $receivedFormId
        ) {
            $junkReasons[] = 'Meta Form ID mismatch. Received: '
                . ($receivedFormId ?: 'Not provided')
                . ', Configured: ' . $configuredFormId;
        }

        // 2. Duplicate detection: same campaign, last 90 days
        $recentLeadIds = Lead::where('campaign_id', $campaign->id)
            ->where('id', '!=', $lead->id)
            ->where('created_at', '>=', now()->subDays(90))
            ->pluck('id');

        if ($recentLeadIds->isNotEmpty()) {
            foreach ($matchedValues as $item) {
                $fieldKey = $item['field_key'];
                $fieldName = $item['field_name'];
                $fieldType = $item['field_type'];
                $value = trim($item['value']);

                if ($value === '') {
                    continue;
                }

                $isPhone = $fieldType === 'phone'
                    || str_contains($fieldKey, 'phone')
                    || str_contains($fieldKey, 'mobile')
                    || str_contains($fieldName, 'phone')
                    || str_contains($fieldName, 'mobile');

                $isEmail = $fieldType === 'email'
                    || str_contains($fieldKey, 'email')
                    || str_contains($fieldName, 'email');

                if (!$isPhone && !$isEmail) {
                    continue;
                }

                $normalizedValue = $isPhone
                    ? preg_replace('/\D+/', '', $value)
                    : strtolower(trim($value));

                if ($normalizedValue === '') {
                    continue;
                }

                $existingValues = LeadValue::where(
                        'campaign_field_id',
                        $item['campaign_field_id']
                    )
                    ->whereIn('lead_id', $recentLeadIds)
                    ->get();

                foreach ($existingValues as $existingValue) {
                    $oldValue = trim((string) $existingValue->field_value);

                    $oldNormalized = $isPhone
                        ? preg_replace('/\D+/', '', $oldValue)
                        : strtolower($oldValue);

                    if (
                        $oldNormalized !== '' &&
                        $oldNormalized === $normalizedValue
                    ) {
                        $lead->is_duplicate = true;
                        $lead->duplicate_of_lead_id = $existingValue->lead_id;
                        $lead->duplicate_remark =
                            'Duplicate ' . ($isPhone ? 'phone' : 'email')
                            . ' matched within the same campaign in the last 90 days.';

                        break 2;
                    }
                }
            }
        }

        // 3. Junk detection
        $suspiciousDomains = [
            'example.com',
            'test.com',
            'fake.com',
            'mailinator.com',
        ];

        foreach ($matchedValues as $item) {
            $value = trim($item['value']);

            if ($value === '') {
                continue;
            }

            $fieldKey = $item['field_key'];
            $fieldName = $item['field_name'];
            $fieldType = $item['field_type'];

            $isPhone = $fieldType === 'phone'
                || str_contains($fieldKey, 'phone')
                || str_contains($fieldKey, 'mobile')
                || str_contains($fieldName, 'phone')
                || str_contains($fieldName, 'mobile');

            $isEmail = $fieldType === 'email'
                || str_contains($fieldKey, 'email')
                || str_contains($fieldName, 'email');

            // Invalid phone
            if ($isPhone) {
                $digits = preg_replace('/\D+/', '', $value);

                if (strlen($digits) < 10 || strlen($digits) > 15) {
                    $junkReasons[] = 'Invalid phone number';
                }
            }

            // Invalid or suspicious email
            if ($isEmail) {
                if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    $junkReasons[] = 'Invalid or suspicious email';
                } else {
                    $domain = strtolower(substr(strrchr($value, '@'), 1));

                    if (in_array($domain, $suspiciousDomains, true)) {
                        $junkReasons[] = 'Invalid or suspicious email';
                    }
                }
            }

            // Test/demo/fake values
            if (preg_match(
                '/test|testing|demo|dummy|fake|sample|asdf|qwerty/i',
                $value
            )) {
                $junkReasons[] = 'Test or demo data detected';
            }

            // Suspicious random text
            $isTextField = in_array($fieldType, ['text', 'textarea'], true);

            if (
                $isTextField &&
                strlen($value) >= 12 &&
                strpos($value, ' ') === false &&
                !preg_match('/[aeiou]/i', $value)
            ) {
                $junkReasons[] = 'Suspicious random text detected';
            }
        }

        // 4. Save flags and reasons
        $junkReasons = array_values(array_unique($junkReasons));

        if (!empty($junkReasons)) {
            $lead->is_junk = true;

            $existingRemark = trim((string) $lead->junk_remark);

            if ($existingRemark !== '') {
                $junkReasons[] = $existingRemark;
                $junkReasons = array_values(array_unique($junkReasons));
            }

            $lead->junk_remark = implode(', ', $junkReasons);
        }

        $lead->save();
    }
}
// namespace App\Http\Controllers;

// use App\Http\Controllers\Controller;
// use App\Models\MetaIntegration;
// use App\Models\MetaLeadLog;
// use App\Models\Lead;
// use App\Models\LeadValue;
// use Illuminate\Http\Request;
// use Illuminate\Support\Facades\DB;
// use Illuminate\Support\Facades\Http;
// use Illuminate\Support\Facades\Log;
// use Illuminate\Support\Str;
// use Carbon\Carbon;
// use Throwable;

// class MetaLeadWebhookController extends Controller
// {
//     public function handle(Request $request)
//     {
//         // Meta's initial webhook verification handshake.
//         if ($request->isMethod('get')) {
//             return $this->verifyWebhook($request);
//         }

//         $rawBody = $request->getContent();
//         $payload = json_decode($rawBody, true);

//         if (!is_array($payload) || !isset($payload['entry'])) {
//             return response('Invalid payload', 400);
//         }

//         $hasFailure = false;

//         foreach ($payload['entry'] as $entry) {
//             $pageId = isset($entry['id']) ? (string) $entry['id'] : '';

//             if (empty($entry['changes']) || !is_array($entry['changes'])) {
//                 continue;
//             }

//             foreach ($entry['changes'] as $change) {
//                 if (!isset($change['field']) || $change['field'] !== 'leadgen') {
//                     continue;
//                 }

//                 $value = isset($change['value']) && is_array($change['value'])
//                     ? $change['value'] : [];

//                 $leadId = isset($value['leadgen_id'])
//                     ? (string) $value['leadgen_id'] : '';

//                 $formId = isset($value['form_id'])
//                     ? (string) $value['form_id'] : '';

//                 $eventPageId = !empty($value['page_id'])
//                     ? (string) $value['page_id'] : $pageId;

//                 if ($leadId === '' || $eventPageId === '') {
//                     Log::warning('Meta webhook: missing leadgen_id or page_id.');
//                     continue;
//                 }

//                 $integration = $this->findIntegration($eventPageId, $formId);

//                 // Unknown, disabled, or unmatched Page/Form.
//                 if (!$integration) {
//                     Log::warning('Meta webhook: no active matching integration.', [
//                         'page_id' => $eventPageId,
//                         'form_id' => $formId,
//                         'leadgen_id' => $leadId,
//                     ]);
//                     continue;
//                 }

//                 // Validate the raw, unmodified request body with the App Secret.
//                 $signature = (string) $request->header('X-Hub-Signature-256', '');
//                 $expected = 'sha256=' . hash_hmac(
//                     'sha256',
//                     $rawBody,
//                     $integration->app_secret
//                 );

//                 // if ($integration->app_secret === '' ||
//                 //     $signature === '' ||
//                 //     !hash_equals($expected, $signature)) {
//                 //     Log::warning('Meta webhook signature validation failed.', [
//                 //         'page_id' => $eventPageId,
//                 //     ]);

//                 //     return response('Invalid signature', 403);
//                 // }
//                 // Validate only if app_secret is configured
//                 if ($integration->app_secret !== '') {
//                     $signature = (string) $request->header('X-Hub-Signature-256', '');
//                     $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $integration->app_secret);

//                     if ($signature === '' || !hash_equals($expected, $signature)) {
//                         Log::warning('Meta webhook signature validation failed.', [
//                             'page_id' => $eventPageId,
//                         ]);
//                         return response('Invalid signature', 403);
//                     }
//                 }

//                 try {
//                     $this->processLead(
//                         $integration,
//                         $leadId,
//                         $eventPageId,
//                         $formId
//                     );
//                 } catch (Throwable $e) {
//                     $hasFailure = true;

//                     Log::error('Meta lead processing failed.', [
//                         'leadgen_id' => $leadId,
//                         'page_id' => $eventPageId,
//                         'error' => $e->getMessage(),
//                     ]);

//                     $log = MetaLeadLog::where('meta_lead_id', $leadId)->first();

//                     if ($log) {
//                         $log->status = 'failed';
//                         $log->error_message = substr($e->getMessage(), 0, 60000);
//                         $log->save();
//                     }
//                 }
//             }
//         }

//         // A non-200 response allows Meta to retry failed deliveries.
//         if ($hasFailure) {
//             return response('Lead processing failed; retry delivery.', 500);
//         }

//         return response('EVENT_RECEIVED', 200);
//     }

//     // private function verifyWebhook(Request $request)
//     // {
//     //     $mode = $request->query('hub_mode', $request->query('hub.mode'));
//     //     $token = $request->query('hub_verify_token', $request->query('hub.verify_token'));
//     //     $challenge = $request->query('hub_challenge', $request->query('hub.challenge'));

//     //     if ($mode !== 'subscribe' || $token === null || $challenge === null) {
//     //         return response('Forbidden', 403);
//     //     }

//     //     // Compare against configured integrations; token is encrypted at rest.
//     //     $integrations = MetaIntegration::all();

//     //     foreach ($integrations as $integration) {
//     //         if ($integration->verify_token !== '' &&
//     //             hash_equals((string) $integration->verify_token, (string) $token)) {
//     //             return response((string) $challenge, 200)
//     //                 ->header('Content-Type', 'text/plain');
//     //         }
//     //     }

//     //     return response('Forbidden', 403);
//     // }
//     private function verifyWebhook(Request $request)
//     {
//         $mode = $request->query('hub_mode') ?? $request->query('hub.mode') ?? $request->input('hub.mode');
//         $token = $request->query('hub_verify_token') ?? $request->query('hub.verify_token') ?? $request->input('hub.verify_token');
//         $challenge = $request->query('hub_challenge') ?? $request->query('hub.challenge') ?? $request->input('hub.challenge');

//         if ($mode !== 'subscribe' || $token === null || $challenge === null) {
//             return response('Forbidden', 403);
//         }

//         // 1. HARDCODED fallback - lets you verify even when DB is empty
//         if (hash_equals('GrossAdsLeadIntegration0099774567', (string) $token)) {
//             return response((string) $challenge, 200)
//                 ->header('Content-Type', 'text/plain');
//         }

//         // 2. Then check DB
//         try {
//             $integrations = MetaIntegration::all();
//             foreach ($integrations as $integration) {
//                 if ($integration->verify_token !== '' &&
//                     hash_equals((string) $integration->verify_token, (string) $token)) {
//                     return response((string) $challenge, 200)
//                         ->header('Content-Type', 'text/plain');
//                 }
//             }
//         } catch (\Throwable $e) {
//             Log::error('verifyWebhook DB error: '.$e->getMessage());
//             // don't throw, still return 403 so Meta gets a proper response
//         }

//         return response('Forbidden', 403);
//     }

//     private function findIntegration($pageId, $formId)
//     {
//         $integrations = MetaIntegration::where('page_id', $pageId)
//             ->where('status', true)
//             ->get();

//         // Prefer an exact Form ID match.
//         foreach ($integrations as $integration) {
//             if ($formId !== '' &&
//                 $integration->form_id !== null &&
//                 (string) $integration->form_id === (string) $formId) {
//                 return $integration;
//             }
//         }

//         // An empty configured Form ID means "accept all forms for this Page".
//         foreach ($integrations as $integration) {
//             if (empty($integration->form_id)) {
//                 return $integration;
//             }
//         }

//         return null;
//     }

//     private function processLead(
//         MetaIntegration $integration,
//         $metaLeadId,
//         $pageId,
//         $formId
//     ) {
//         $existingLog = MetaLeadLog::where('meta_lead_id', $metaLeadId)->first();

//         if ($existingLog && $existingLog->status === 'processed') {
//             return; // Duplicate webhook delivery: already saved.
//         }

//         if (!$existingLog) {
//             $existingLog = new MetaLeadLog();
//             $existingLog->integration_id = $integration->id;
//             $existingLog->meta_lead_id = $metaLeadId;
//         }

//         $existingLog->page_id = $pageId;
//         $existingLog->form_id = $formId ?: null;
//         $existingLog->status = 'processing';
//         $existingLog->error_message = null;
//         $existingLog->save();

//         try {
//             $version = env('META_GRAPH_VERSION', 'v26.0');
//             $version = trim($version, '/');

//             $response = Http::timeout(25)->get(
//                 'https://graph.facebook.com/' . $version . '/' . $metaLeadId,
//                 [
//                     'fields' => 'id,created_time,form_id,field_data,ad_id',
//                     'access_token' => $integration->page_access_token,
//                 ]
//             );

//             if (!$response->successful()) {
//                 throw new \RuntimeException(
//                     'Meta Graph API returned HTTP ' . $response->status() .
//                     ': ' . $response->body()
//                 );
//             }

//             $metaData = $response->json();

//             if (!is_array($metaData) || empty($metaData['id'])) {
//                 throw new \RuntimeException('Meta API response did not contain a lead ID.');
//             }

//             $campaign = $integration->campaign;

//             if (!$campaign) {
//                 throw new \RuntimeException('Configured GrossAds campaign no longer exists.');
//             }

//             $fieldData = [];
//             foreach ((array) (isset($metaData['field_data']) ? $metaData['field_data'] : []) as $item) {
//                 if (!isset($item['name'])) {
//                     continue;
//                 }

//                 $fieldName = $this->normaliseKey($item['name']);
//                 $values = isset($item['values']) ? $item['values'] : [];
//                 $fieldData[$fieldName] = is_array($values)
//                     ? implode(', ', array_map('strval', $values))
//                     : (string) $values;
//             }

//             DB::transaction(function () use (
//                 $integration,
//                 $metaLeadId,
//                 $metaData,
//                 $fieldData,
//                 $campaign,
//                 $existingLog
//             ) {
//                 // A prior failed attempt may already have created the GrossAds lead.
//                 $lead = Lead::where('lead_reference', 'META-' . $metaLeadId)->first();

//                 if (!$lead) {
//                     $lead = new Lead();
//                     $lead->campaign_id = $campaign->id;
//                     $lead->publisher_id = $integration->publisher_id;
//                     $lead->advertiser_id = $campaign->advertiser_id;
//                     $lead->lead_reference = 'META-' . $metaLeadId;
//                     $lead->status = 'new';
//                     $lead->source = 'meta_lead_ads';
//                     $lead->ip_address = null;
//                     $lead->user_agent = 'Meta Lead Ads Webhook';

//                     if (!empty($metaData['created_time'])) {
//                         $lead->submitted_at = Carbon::parse($metaData['created_time']);
//                     } else {
//                         $lead->submitted_at = Carbon::now();
//                     }

//                     $lead->save();
//                 }

//                 // Match Meta's field names to the dynamic fields configured in GrossAds.
//                 $fields = $campaign->fields()->get();

//                 foreach ($fields as $campaignField) {
//                     $candidateKeys = [
//                         $this->normaliseKey($campaignField->field_key),
//                         $this->normaliseKey($campaignField->field_name),
//                     ];

//                     // Common Meta/GrossAds field name differences.
//                     $aliases = [
//                         'name' => ['fullname', 'full_name', 'name'],
//                         'fullname' => ['fullname', 'full_name', 'name'],
//                         'email' => ['email', 'emailaddress'],
//                         'phone' => ['phone', 'phonenumber', 'mobile', 'mobilephone'],
//                         'mobile' => ['mobile', 'phonenumber', 'phone', 'mobilephone'],
//                         'city' => ['city', 'town'],
//                         'state' => ['state', 'province'],
//                         'zip' => ['zip', 'zipcode', 'postalcode', 'postcode'],
//                         'country' => ['country'],
//                     ];

//                     foreach ($candidateKeys as $candidateKey) {
//                         if (isset($aliases[$candidateKey])) {
//                             $candidateKeys = array_merge(
//                                 $candidateKeys,
//                                 $aliases[$candidateKey]
//                             );
//                         }
//                     }

//                     $candidateKeys = array_unique($candidateKeys);
//                     $matchedValue = null;
//                     $found = false;

//                     foreach ($candidateKeys as $key) {
//                         if ($key !== '' && array_key_exists($key, $fieldData)) {
//                             $matchedValue = $fieldData[$key];
//                             $found = true;
//                             break;
//                         }
//                     }

//                     if (!$found) {
//                         continue;
//                     }

//                     $leadValue = LeadValue::firstOrNew([
//                         'lead_id' => $lead->id,
//                         'campaign_field_id' => $campaignField->id,
//                     ]);

//                     $leadValue->field_value = $matchedValue;
//                     $leadValue->save();
//                 }

//                 $existingLog->lead_id = $lead->id;
//                 $existingLog->status = 'processed';
//                 $existingLog->error_message = null;
//                 $existingLog->save();
//             });
//         } catch (Throwable $e) {
//             $existingLog->status = 'failed';
//             $existingLog->error_message = substr($e->getMessage(), 0, 60000);
//             $existingLog->save();

//             throw $e;
//         }
//     }

//     private function normaliseKey($value)
//     {
//         return strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string) $value));
//     }
// }

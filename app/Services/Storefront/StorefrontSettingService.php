<?php

namespace App\Services\Storefront;

use App\BusinessLocation;
use App\Services\Storefront\Homepage\HomepageSectionService;
use App\StorefrontSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Reads and persists storefront settings from the database.
 */
class StorefrontSettingService
{
    private const CACHE_KEY = 'storefront_settings_';

    /**
     * Decoded settings per business for the current HTTP request (the blob can approach 1 MB
     * and get() runs several times per request). PHP-FPM resets statics between requests.
     *
     * @var array<int, array<string, mixed>>
     */
    private static array $requestMemo = [];

    /** Blobs larger than this are treated as poisoned (usually leftover inline SVG) and scrubbed. */
    private const OVERSIZED_BLOB_BYTES = 1_000_000;

    /** Reject homepage section POST bodies larger than this (library paths are tiny). */
    public const MAX_HOMEPAGE_SECTIONS_POST_BYTES = 512_000;

    /** Footer link menus beside the brand column (POS editor, API, and Qwik grid agree on this). */
    public const FOOTER_MAX_COLUMNS = 4;

    public const FOOTER_MAX_LINKS = 12;

    public function defaults(): array
    {
        return [
            'selling_location_ids' => [],
            'default_fulfillment_location_id' => null,
            'cod_enabled' => true,
            'cod_allowed_emails' => [],
            'gateway' => [
                'provider' => null,
                'api_key' => null,
                'enabled' => false,
                'fawry' => [
                    'merchant_code' => '',
                    'security_key' => null,
                    'staging' => false,
                ],
                'geidea' => [
                    'mode' => 'test',
                    'region' => 'EGY-PROD',
                    'currency' => 'EGP',
                    'language' => 'en',
                    'ui_mode' => 'modal',
                    'hpp_profile' => 'simple',
                    'logo_url' => '',
                    'header_color' => '',
                    'hide_geidea_logo' => false,
                    'receipt_page' => false,
                    'test_public_key' => '',
                    'test_api_password' => null,
                    'live_public_key' => '',
                    'live_api_password' => null,
                ],
            ],
            'shipping' => [
                'flat_rate' => 0,
                'free_shipping_threshold' => 0,
                'hide_rates_until_address' => true,
            ],
            'couriers' => [
                'bosta' => [
                    'enabled' => false,
                    'api_key' => null,
                    'staging' => false,
                ],
            ],
            'digital' => [
                'enabled' => true,
                'accounts_store_profile_id' => 17,
                'primary_product_id' => null,
                'secondary_product_id' => null,
                'gift_card_product_id' => null,
                // sell = final POS sale (default); quotation = draft quotation (Accounts workflow)
                'pos_document_type' => 'sell',
                // When false: credentials only on staff_note (not sell line / account / email / invoice description)
                'expose_credentials_to_customer' => true,
                // PDP “Ask about product” WhatsApp (digits); falls back to contact.whatsapp when empty
                'ask_whatsapp' => '',
                // Digital PDP FAQ accordion (plain text EN/AR); seeded with Sigma-style defaults
                'pdp_faqs' => $this->defaultDigitalPdpFaqs(),
            ],
            'contact' => [
                'phone' => '',
                'email' => '',
                'whatsapp' => '',
            ],
            // Trade-in notify inbox (enabled via STOREFRONT_SELL_TO_US env).
            'sell_to_us' => [
                'notify_email' => '',
            ],
            // Request-a-product notify inbox (enabled via STOREFRONT_REQUEST_PRODUCT env).
            'request_product' => [
                'notify_email' => '',
            ],
            // New website order staff alerts (empty = contact inbox).
            // unpaid_abandon_after_hours: delete unpaid online checkouts after N hours (0 = off).
            'orders' => [
                'notify_email' => '',
                'unpaid_abandon_after_hours' => 24,
            ],
            'social' => [
                'facebook' => '',
                'instagram' => '',
                'tiktok' => '',
                'youtube' => '',
            ],
            'announcement' => [
                'message' => [
                    'en' => '',
                    'ar' => '',
                ],
                'link' => '',
                'enabled' => false,
            ],
            'theme' => [
                'accent_color' => '#00d4aa',
            ],
            // Browser tab icon: uploaded file and/or external URL.
            'favicon' => [
                'image' => null,
                'url' => '',
            ],
            // Header logo override: uploaded file and/or external URL (falls back to POS business logo).
            'logo' => [
                'image' => null,
                'url' => '',
            ],
            // Optional mobile/responsive header logo (max-width 1023px). Falls back to `logo`.
            'logo_mobile' => [
                'image' => null,
                'url' => '',
            ],
            // Shop mega Physical column (ordered links + optional group headers).
            'shop_menu' => [
                'physical' => [],
            ],
            'sale_badge' => [
                'mode' => 'percent',
                'text' => [
                    'en' => 'Sale',
                    'ar' => 'تخفيض',
                ],
            ],
            'catalog' => [
                'show_availability_on_cards' => true,
            ],
            'maintenance_mode' => false,
            'reward_points' => [
                'name' => [
                    'en' => 'Reward Points',
                    'ar' => 'نقاط المكافآت',
                ],
            ],
            'turnstile' => [
                'site_key' => '',
                'secret_key' => null,
            ],
            'promo_codes' => [
                'enabled_at_checkout' => true,
                'allow_stacking' => false,
            ],
            // Footer payment method icons (label + uploaded file or external URL).
            'payment_icons' => [],
            // About page team cards (photo, name, role, social links).
            'about_team' => $this->defaultAboutTeam(),
            // Footer contact column title + up to 3 editable link menus.
            'footer' => $this->defaultFooter(),
            // Homepage / category promotional banners (image + link).
            'banners' => [],
            // Ordered homepage section builder (see Homepage\SectionTypeRegistry).
            'homepage_sections' => [],
            'newsletter' => [
                'enabled' => false,
                'provider' => null,
                'double_opt_in' => true,
                'mailchimp' => [
                    'api_key' => null,
                    'audience_id' => '',
                ],
                'mailerlite' => [
                    'api_token' => null,
                    'group_id' => '',
                ],
                'aweber' => [
                    'access_token' => null,
                    'account_id' => '',
                    'list_id' => '',
                ],
            ],
        ];
    }

    public function get(int $businessId): array
    {
        if (isset(self::$requestMemo[$businessId])) {
            return self::$requestMemo[$businessId];
        }

        $settings = Cache::remember(self::CACHE_KEY.$businessId, 300, function () use ($businessId) {
            return $this->loadSettingsArray($businessId);
        });

        // Long-lived CLI processes (queue workers, scheduler, tests) must re-read the shared cache.
        if (! app()->runningInConsole()) {
            self::$requestMemo[$businessId] = $settings;
        }

        return $settings;
    }

    /** Drop the cached settings blob (shared cache + this request's copy) after any write. */
    public static function forgetCache(int $businessId): void
    {
        unset(self::$requestMemo[$businessId]);
        Cache::forget(self::CACHE_KEY.$businessId);
    }

    /**
     * Persist homepage sections without Eloquent JSON cast round-trips.
     * Oversized blobs (legacy inline SVG) are surgically replaced so PHP never
     * json_encode()s multi‑MB markup (OOM at Casts/Json.php).
     *
     * @param  array<int, mixed>  $sections
     * @return array<int, array<string, mixed>> normalized sections
     */
    public function saveHomepageSections(int $businessId, array $sections): array
    {
        $normalized = $this->homepageSections()->normalizeSections($sections, $businessId);
        $encodedSections = json_encode($normalized, JSON_UNESCAPED_UNICODE);
        if ($encodedSections === false) {
            throw new \RuntimeException('Could not encode homepage sections.');
        }

        $raw = DB::table('storefront_settings')->where('business_id', $businessId)->value('value');
        $blobBytes = $this->measureBlobBytes($raw);

        Log::warning('storefront.homepage_sections.save.start', [
            'business_id' => $businessId,
            'blob_bytes' => $blobBytes,
            'sections_bytes' => strlen($encodedSections),
            'mem_bytes' => memory_get_usage(true),
            'peak_bytes' => memory_get_peak_usage(true),
        ]);

        if (is_array($raw)) {
            // Hydrated JSON array — clear poison before encode (never Eloquent-cast 900MB).
            $this->stripInlineSvgFromArray($raw);
            $this->stripOversizedStringsFromArray($raw, 50_000);
            $raw['homepage_sections'] = $normalized;
            $merged = array_replace_recursive($this->defaults(), $raw);
            $merged['homepage_sections'] = $normalized;
            $this->stripOversizedStringsFromArray($merged, 50_000);
            $payload = json_encode($merged, JSON_UNESCAPED_UNICODE);
            if (is_string($payload) && strlen($payload) >= self::OVERSIZED_BLOB_BYTES) {
                $fresh = $this->defaults();
                $fresh['homepage_sections'] = $normalized;
                $payload = json_encode($fresh, JSON_UNESCAPED_UNICODE);
            }
        } elseif (is_string($raw) && $raw !== '') {
            if (strlen($raw) >= self::OVERSIZED_BLOB_BYTES) {
                // Avoid json_decode of multi‑MB poisoned blobs — swap homepage_sections in-place.
                $payload = $this->replaceJsonKeyValue($raw, 'homepage_sections', $encodedSections);
                $decodedOk = false;
                if (is_string($payload)) {
                    json_decode($payload);
                    $decodedOk = json_last_error() === JSON_ERROR_NONE;
                }
                if (! $decodedOk) {
                    Log::error('storefront.homepage_sections.save.surgical_replace_failed', [
                        'business_id' => $businessId,
                        'json_error' => json_last_error_msg(),
                    ]);
                    // Last resort: keep defaults + new sections (preserves nothing from poison blob).
                    $fresh = $this->defaults();
                    $fresh['homepage_sections'] = $normalized;
                    $payload = json_encode($fresh, JSON_UNESCAPED_UNICODE);
                } elseif (strlen($payload) >= self::OVERSIZED_BLOB_BYTES) {
                    $payload = $this->stripInlineSvgKeysFromJsonString($payload) ?? $payload;
                }
            } else {
                $data = json_decode($raw, true);
                if (! is_array($data)) {
                    $data = [];
                }
                $this->stripInlineSvgFromArray($data);
                $data['homepage_sections'] = $normalized;
                $payload = json_encode(array_replace_recursive($this->defaults(), $data), JSON_UNESCAPED_UNICODE);
            }
        } else {
            $fresh = $this->defaults();
            $fresh['homepage_sections'] = $normalized;
            $payload = json_encode($fresh, JSON_UNESCAPED_UNICODE);
        }

        if (! is_string($payload) || $payload === '') {
            throw new \RuntimeException('Could not build storefront settings payload.');
        }

        Log::warning('storefront.homepage_sections.save.write', [
            'business_id' => $businessId,
            'payload_bytes' => strlen($payload),
            'mem_bytes' => memory_get_usage(true),
            'peak_bytes' => memory_get_peak_usage(true),
        ]);

        $this->writeValueJsonString($businessId, $payload);
        self::forgetCache($businessId);

        return $normalized;
    }

    /**
     * One-shot scrub of oversized / inline-SVG junk from the settings blob (ops / artisan).
     *
     * @return array{
     *   business_id: int,
     *   before_bytes: int,
     *   after_bytes: int,
     *   removed_keys: int,
     *   cleared_strings: array<string, int>,
     *   reset_homepage_sections: bool,
     *   raw_type: string
     * }
     */
    public function scrubInlineSvgFromStoredSettings(int $businessId): array
    {
        $raw = DB::table('storefront_settings')->where('business_id', $businessId)->value('value');
        $before = $this->measureBlobBytes($raw);
        $removed = 0;
        $cleared = [];
        $resetHomepage = false;
        $rawType = get_debug_type($raw);

        if (is_array($raw)) {
            // PDO/MySQL often returns JSON columns as arrays — string surgical replace never runs.
            $removed = $this->stripInlineSvgFromArray($raw);
            $cleared = $this->stripOversizedStringsFromArray($raw, 50_000);
            $raw['homepage_sections'] = [];
            $resetHomepage = true;
            $data = array_replace_recursive($this->defaults(), $raw);
            $data['homepage_sections'] = [];
            $cleared = array_merge($cleared, $this->stripOversizedStringsFromArray($data, 50_000));
            $payload = json_encode($data, JSON_UNESCAPED_UNICODE);
        } elseif (is_string($raw) && $raw !== '') {
            $working = $raw;
            // Do not walk/rebuild 900MB strings looking for svg_markup — lean top-level keys instead.
            if (strlen($working) >= self::OVERSIZED_BLOB_BYTES) {
                $sizes = $this->measureTopLevelJsonKeySizes($working);
                Log::warning('storefront.settings.scrub_top_level_sizes', [
                    'business_id' => $businessId,
                    'sizes' => $sizes,
                ]);
                foreach ($sizes as $key => $size) {
                    if ($size > 50_000) {
                        $cleared['(top) '.$key] = $size;
                    }
                }
                $leaned = $this->leanOversizedTopLevelJsonValues($working, 50_000);
                if (is_string($leaned)) {
                    $working = $leaned;
                }
                if (isset($sizes['homepage_sections']) || array_key_exists('homepage_sections', $sizes)) {
                    $resetHomepage = true;
                }
            } else {
                $stripped = $this->stripInlineSvgKeysFromJsonString($working);
                if (is_string($stripped)) {
                    $working = $stripped;
                }
            }

            if (strlen($working) >= self::OVERSIZED_BLOB_BYTES) {
                $replaced = $this->replaceJsonKeyValue($working, 'homepage_sections', '[]');
                if (is_string($replaced)) {
                    $working = $replaced;
                    $resetHomepage = true;
                }
            }

            // Still huge — do not json_decode poison; write lean defaults.
            if (strlen($working) >= self::OVERSIZED_BLOB_BYTES) {
                Log::warning('storefront.settings.scrub_nuclear_reset', [
                    'business_id' => $businessId,
                    'before_bytes' => $before,
                    'working_bytes' => strlen($working),
                ]);
                $data = $this->defaults();
                $data['homepage_sections'] = [];
                $resetHomepage = true;
                $cleared['(nuclear_reset)'] = $before;
                $payload = json_encode($data, JSON_UNESCAPED_UNICODE);
            } else {
                $data = json_decode($working, true);
                if (! is_array($data)) {
                    $data = $this->defaults();
                } else {
                    $removed = $this->stripInlineSvgFromArray($data);
                    $cleared = array_merge($cleared, $this->stripOversizedStringsFromArray($data, 50_000));
                    $data = array_replace_recursive($this->defaults(), $data);
                    $data = $this->coerceStructuredSettingsKeys($data);
                }
                // Poison lived under newsletter (seen in production ~898MB) — always restore clean block after lean.
                if (isset($cleared['(top) newsletter']) || ! is_array($data['newsletter'] ?? null)) {
                    $data['newsletter'] = $this->defaults()['newsletter'];
                    $cleared['newsletter'] = $cleared['newsletter'] ?? ($cleared['(top) newsletter'] ?? 0);
                }
                if ($resetHomepage || $before >= self::OVERSIZED_BLOB_BYTES) {
                    // Keep homepage_sections from lean when they were small; only force empty if still poisoned.
                    if (! is_array($data['homepage_sections'] ?? null)) {
                        $data['homepage_sections'] = [];
                        $resetHomepage = true;
                    }
                } elseif (isset($data['homepage_sections'])) {
                    $data['homepage_sections'] = $this->homepageSections()->normalizeSections(
                        $data['homepage_sections'],
                        $businessId
                    );
                }
                $cleared = array_merge($cleared, $this->stripOversizedStringsFromArray($data, 50_000));
                $payload = json_encode($data, JSON_UNESCAPED_UNICODE);
            }
        } else {
            return [
                'business_id' => $businessId,
                'before_bytes' => 0,
                'after_bytes' => 0,
                'removed_keys' => 0,
                'cleared_strings' => [],
                'reset_homepage_sections' => false,
                'raw_type' => $rawType,
            ];
        }

        if (! is_string($payload)) {
            throw new \RuntimeException('Scrub failed to encode settings.');
        }

        // Never write another multi‑MB blob back.
        if (strlen($payload) >= self::OVERSIZED_BLOB_BYTES) {
            Log::warning('storefront.settings.scrub_payload_still_oversized', [
                'business_id' => $businessId,
                'payload_bytes' => strlen($payload),
            ]);
            $payload = json_encode(array_merge($this->defaults(), ['homepage_sections' => []]), JSON_UNESCAPED_UNICODE);
            $resetHomepage = true;
            $cleared['(final_nuclear_reset)'] = $before;
        }

        $this->writeValueJsonString($businessId, $payload);
        self::forgetCache($businessId);

        return [
            'business_id' => $businessId,
            'before_bytes' => $before,
            'after_bytes' => is_string($payload) ? strlen($payload) : 0,
            'removed_keys' => $removed,
            'cleared_strings' => $cleared,
            'reset_homepage_sections' => $resetHomepage,
            'raw_type' => $rawType,
        ];
    }

    /**
     * Inspect largest values in the settings blob (no write).
     *
     * @return array{business_id: int, blob_bytes: int, raw_type: string, largest: array<string, int>}
     */
    public function inspectSettingsBlob(int $businessId, int $limit = 25): array
    {
        $raw = DB::table('storefront_settings')->where('business_id', $businessId)->value('value');
        $blobBytes = $this->measureBlobBytes($raw);
        $rawType = get_debug_type($raw);
        $largest = [];

        if (is_array($raw)) {
            $largest = $this->collectLargestStrings($raw, $limit);
            // Also top-level key totals.
            foreach ($raw as $key => $value) {
                if (! is_string($key)) {
                    continue;
                }
                $size = is_string($value) ? strlen($value) : (is_array($value) ? $this->estimateArrayBytes($value) : 8);
                $largest['(top) '.$key] = $size;
            }
            arsort($largest);
            $largest = array_slice($largest, 0, $limit, true);
        } elseif (is_string($raw) && $raw !== '') {
            $largest = $this->measureTopLevelJsonKeySizes($raw);
            $largest = array_slice($largest, 0, $limit, true);
        }

        return [
            'business_id' => $businessId,
            'blob_bytes' => $blobBytes,
            'raw_type' => $rawType,
            'largest' => $largest,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function loadSettingsArray(int $businessId): array
    {
        $raw = DB::table('storefront_settings')->where('business_id', $businessId)->value('value');
        if ($raw === null || $raw === '' || $raw === []) {
            return $this->homepageSections()->ensureSections($this->defaults());
        }

        $blobBytes = $this->measureBlobBytes($raw);
        if ($blobBytes >= self::OVERSIZED_BLOB_BYTES) {
            Log::warning('storefront.settings.oversized_blob_auto_scrub', [
                'business_id' => $businessId,
                'blob_bytes' => $blobBytes,
                'mem_bytes' => memory_get_usage(true),
            ]);
            // Heal DB so subsequent requests stay small.
            try {
                $this->scrubInlineSvgFromStoredSettings($businessId);
                $raw = DB::table('storefront_settings')->where('business_id', $businessId)->value('value');
            } catch (\Throwable $e) {
                Log::error('storefront.settings.auto_scrub_failed', [
                    'business_id' => $businessId,
                    'error' => $e->getMessage(),
                ]);
                // Fall through with surgical empty homepage_sections if still a string.
                if (is_string($raw)) {
                    $raw = $this->replaceJsonKeyValue($raw, 'homepage_sections', '[]') ?? '{}';
                }
            }
        }

        if (is_array($raw)) {
            $this->stripInlineSvgFromArray($raw);
            $data = $raw;
        } else {
            $data = json_decode((string) $raw, true);
            if (! is_array($data)) {
                $data = [];
            }
            $this->stripInlineSvgFromArray($data);
        }

        $merged = array_replace_recursive($this->defaults(), $data);
        if (array_key_exists('about_team', $data)) {
            $merged['about_team'] = $this->normalizeAboutTeam($data['about_team']);
        }
        $merged = $this->withNormalizedDigital($merged, $data);

        return $this->homepageSections()->ensureSections(
            $this->withNormalizedShopMenu(
                $this->withNormalizedLogoMobile(
                    $this->withNormalizedLogo(
                        $this->withNormalizedFavicon(
                            $this->withNormalizedFooter(
                                $this->normalizeLocalized($merged)
                            )
                        )
                    )
                )
            )
        );
    }

    /**
     * Replace recursively-merged favicon with a clean normalized structure.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function withNormalizedFavicon(array $settings): array
    {
        $settings['favicon'] = $this->normalizeFavicon($settings['favicon'] ?? null);

        return $settings;
    }

    /**
     * Replace recursively-merged logo with a clean normalized structure.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function withNormalizedLogo(array $settings): array
    {
        $settings['logo'] = $this->normalizeLogo($settings['logo'] ?? null);

        return $settings;
    }

    /**
     * Replace recursively-merged mobile logo with a clean normalized structure.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function withNormalizedLogoMobile(array $settings): array
    {
        $settings['logo_mobile'] = $this->normalizeLogo($settings['logo_mobile'] ?? null);

        return $settings;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function withNormalizedShopMenu(array $settings): array
    {
        $settings['shop_menu'] = $this->normalizeShopMenu($settings['shop_menu'] ?? null);

        return $settings;
    }

    /**
     * Replace recursively-merged footer with a clean normalized structure.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function withNormalizedFooter(array $settings): array
    {
        $settings['footer'] = $this->normalizeFooter($settings['footer'] ?? null);

        return $settings;
    }

    private function writeValueJsonString(int $businessId, string $payload): void
    {
        $now = now();
        $exists = DB::table('storefront_settings')->where('business_id', $businessId)->exists();
        if ($exists) {
            DB::table('storefront_settings')->where('business_id', $businessId)->update([
                'value' => $payload,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('storefront_settings')->insert([
                'business_id' => $businessId,
                'value' => $payload,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function measureBlobBytes(mixed $raw): int
    {
        if (is_string($raw)) {
            return strlen($raw);
        }
        if (is_array($raw)) {
            // Do not json_encode huge hydrated arrays (would double memory).
            return $this->estimateArrayBytes($raw);
        }

        return 0;
    }

    /**
     * @param  array<mixed>  $data
     */
    private function estimateArrayBytes(array $data): int
    {
        $bytes = 0;
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $bytes += strlen($key);
            }
            if (is_string($value)) {
                $bytes += strlen($value);
            } elseif (is_array($value)) {
                $bytes += $this->estimateArrayBytes($value);
            } else {
                $bytes += 8;
            }
        }

        return $bytes;
    }

    /**
     * Recursively remove inline SVG fields from a settings array (in place).
     *
     * @param  array<mixed>  $data
     */
    private function stripInlineSvgFromArray(array &$data): int
    {
        $removed = 0;
        foreach ($data as $key => &$value) {
            if (($key === 'svg_markup' || $key === 'svg_markup_b64') && is_string($value)) {
                unset($data[$key]);
                $removed++;
                continue;
            }
            if (is_array($value)) {
                $removed += $this->stripInlineSvgFromArray($value);
            }
        }
        unset($value);

        return $removed;
    }

    /**
     * Empty any string values over $maxBytes (in place). Returns path => former byte size.
     *
     * @param  array<mixed>  $data
     * @return array<string, int>
     */
    private function stripOversizedStringsFromArray(array &$data, int $maxBytes, string $path = ''): array
    {
        $cleared = [];
        foreach ($data as $key => &$value) {
            $p = $path === '' ? (string) $key : $path.'.'.$key;
            if (is_string($value)) {
                $len = strlen($value);
                if ($len > $maxBytes) {
                    $cleared[$p] = $len;
                    $value = '';
                }
            } elseif (is_array($value)) {
                $cleared = array_merge($cleared, $this->stripOversizedStringsFromArray($value, $maxBytes, $p));
            }
        }
        unset($value);

        return $cleared;
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string, int>
     */
    private function collectLargestStrings(array $data, int $limit, string $path = ''): array
    {
        $found = [];
        foreach ($data as $key => $value) {
            $p = $path === '' ? (string) $key : $path.'.'.$key;
            if (is_string($value)) {
                $len = strlen($value);
                if ($len > 1024) {
                    $found[$p] = $len;
                }
            } elseif (is_array($value)) {
                $found = array_merge($found, $this->collectLargestStrings($value, $limit, $p));
            }
        }
        arsort($found);

        return array_slice($found, 0, $limit, true);
    }

    /**
     * Measure byte size of each top-level JSON object value without full decode.
     *
     * @return array<string, int>
     */
    public function measureTopLevelJsonKeySizes(string $json): array
    {
        $json = ltrim($json);
        if ($json === '' || ($json[0] ?? '') !== '{') {
            return ['_root' => strlen($json)];
        }

        $len = strlen($json);
        $i = 1;
        $sizes = [];

        while ($i < $len) {
            while ($i < $len && (ctype_space($json[$i]) || $json[$i] === ',')) {
                $i++;
            }
            if ($i >= $len || $json[$i] === '}') {
                break;
            }
            if ($json[$i] !== '"') {
                break;
            }

            $keyStart = $i;
            $keyEnd = $this->skipJsonString($json, $i);
            if ($keyEnd === null) {
                break;
            }
            $keyLiteral = substr($json, $keyStart, $keyEnd - $keyStart);
            $key = json_decode($keyLiteral);
            if (! is_string($key)) {
                $key = '(invalid_key)';
            }
            $i = $keyEnd;
            while ($i < $len && ctype_space($json[$i])) {
                $i++;
            }
            if ($i >= $len || $json[$i] !== ':') {
                break;
            }
            $i++;
            while ($i < $len && ctype_space($json[$i])) {
                $i++;
            }
            $valueStart = $i;
            $valueEnd = $this->skipJsonValue($json, $i);
            if ($valueEnd === null) {
                break;
            }
            $sizes[$key] = $valueEnd - $valueStart;
            $i = $valueEnd;
        }

        arsort($sizes);

        return $sizes;
    }

    /**
     * Rebuild a JSON object, replacing any top-level value larger than $maxValueBytes
     * with [] / {} / "" / null (matching the original value type). Avoids copying huge values.
     */
    public function leanOversizedTopLevelJsonValues(string $json, int $maxValueBytes): ?string
    {
        $json = ltrim($json);
        if ($json === '' || ($json[0] ?? '') !== '{') {
            return null;
        }

        $len = strlen($json);
        $i = 1;
        $parts = [];

        while ($i < $len) {
            while ($i < $len && (ctype_space($json[$i]) || $json[$i] === ',')) {
                $i++;
            }
            if ($i >= $len || $json[$i] === '}') {
                break;
            }
            if ($json[$i] !== '"') {
                return null;
            }

            $keyStart = $i;
            $keyEnd = $this->skipJsonString($json, $i);
            if ($keyEnd === null) {
                return null;
            }
            $i = $keyEnd;
            while ($i < $len && ctype_space($json[$i])) {
                $i++;
            }
            if ($i >= $len || $json[$i] !== ':') {
                return null;
            }
            $i++;
            while ($i < $len && ctype_space($json[$i])) {
                $i++;
            }
            $valueStart = $i;
            $valueEnd = $this->skipJsonValue($json, $i);
            if ($valueEnd === null) {
                return null;
            }

            $keyLiteral = substr($json, $keyStart, $keyEnd - $keyStart);
            $valueSize = $valueEnd - $valueStart;
            if ($valueSize > $maxValueBytes) {
                $first = $json[$valueStart] ?? '';
                $replacement = match ($first) {
                    '[' => '[]',
                    '{' => '{}',
                    '"' => '""',
                    default => 'null',
                };
                $parts[] = $keyLiteral.':'.$replacement;
            } else {
                $parts[] = $keyLiteral.':'.substr($json, $valueStart, $valueSize);
            }
            $i = $valueEnd;
        }

        return '{'.implode(',', $parts).'}';
    }

    /**
     * @return int|null index after the closing quote
     */
    private function skipJsonString(string $json, int $start): ?int
    {
        $len = strlen($json);
        if ($start >= $len || $json[$start] !== '"') {
            return null;
        }
        $i = $start + 1;
        while ($i < $len) {
            $c = $json[$i];
            if ($c === '\\') {
                $i += 2;
                continue;
            }
            if ($c === '"') {
                return $i + 1;
            }
            $i++;
        }

        return null;
    }

    /**
     * @return int|null index after the value
     */
    private function skipJsonValue(string $json, int $start): ?int
    {
        $len = strlen($json);
        if ($start >= $len) {
            return null;
        }
        $c = $json[$start];
        if ($c === '"') {
            return $this->skipJsonString($json, $start);
        }
        if ($c === '{' || $c === '[') {
            $open = $c;
            $close = $c === '{' ? '}' : ']';
            $depth = 0;
            $inString = false;
            $escape = false;
            for ($i = $start; $i < $len; $i++) {
                $ch = $json[$i];
                if ($inString) {
                    if ($escape) {
                        $escape = false;
                        continue;
                    }
                    if ($ch === '\\') {
                        $escape = true;
                        continue;
                    }
                    if ($ch === '"') {
                        $inString = false;
                    }
                    continue;
                }
                if ($ch === '"') {
                    $inString = true;
                    continue;
                }
                if ($ch === $open) {
                    $depth++;
                } elseif ($ch === $close) {
                    $depth--;
                    if ($depth === 0) {
                        return $i + 1;
                    }
                }
            }

            return null;
        }

        // number / true / false / null
        $i = $start;
        while ($i < $len && ! in_array($json[$i], [',', '}', ']'], true) && ! ctype_space($json[$i])) {
            $i++;
        }

        return $i > $start ? $i : null;
    }

    /**
     * Remove "svg_markup" / "svg_markup_b64" string properties from a JSON document
     * without json_decode (avoids allocating the huge string values as PHP arrays).
     */
    public function stripInlineSvgKeysFromJsonString(string $json): ?string
    {
        $keys = ['svg_markup_b64', 'svg_markup'];
        foreach ($keys as $key) {
            $json = $this->stripJsonStringProperty($json, $key);
            if ($json === null) {
                return null;
            }
        }
        // Clean dangling commas left by removals.
        $cleaned = preg_replace('/,\s*([}\]])/', '$1', $json);

        return is_string($cleaned) ? $cleaned : $json;
    }

    private function stripJsonStringProperty(string $json, string $key): ?string
    {
        // Require `":` after the key so "svg_markup" does not match inside "svg_markup_b64".
        $needle = '"'.$key.'":';
        $offset = 0;
        $out = '';
        $len = strlen($json);

        while (($pos = strpos($json, $needle, $offset)) !== false) {
            $i = $pos + strlen($needle);
            while ($i < $len && ctype_space($json[$i])) {
                $i++;
            }
            if ($i >= $len || $json[$i] !== '"') {
                // Non-string value — skip past the key name only.
                $out .= substr($json, $offset, ($pos + strlen('"'.$key.'"')) - $offset);
                $offset = $pos + strlen('"'.$key.'"');
                continue;
            }
            // Parse JSON string value.
            $i++;
            while ($i < $len) {
                $c = $json[$i];
                if ($c === '\\') {
                    $i += 2;
                    continue;
                }
                if ($c === '"') {
                    $i++;
                    break;
                }
                $i++;
            }
            while ($i < $len && ctype_space($json[$i])) {
                $i++;
            }
            $tookTrailingComma = false;
            if ($i < $len && $json[$i] === ',') {
                $i++;
                $tookTrailingComma = true;
            }

            // Drop a preceding comma only when there was no trailing comma.
            $start = $pos;
            if (! $tookTrailingComma) {
                $j = $pos - 1;
                while ($j >= $offset && ctype_space($json[$j])) {
                    $j--;
                }
                if ($j >= $offset && $json[$j] === ',') {
                    $start = $j;
                }
            }

            $out .= substr($json, $offset, $start - $offset);
            $offset = $i;
        }

        $out .= substr($json, $offset);

        return $out;
    }

    /**
     * Replace a top-level JSON array/object value for $key without full decode.
     * Returns null on failure.
     */
    public function replaceJsonKeyValue(string $json, string $key, string $newValueJson): ?string
    {
        $needle = '"'.$key.'"';
        $pos = strpos($json, $needle);
        if ($pos === false) {
            $json = rtrim($json);
            if (! str_ends_with($json, '}')) {
                return null;
            }

            return substr($json, 0, -1).','.$needle.':'.$newValueJson.'}';
        }

        $colon = strpos($json, ':', $pos + strlen($needle));
        if ($colon === false) {
            return null;
        }
        $i = $colon + 1;
        $len = strlen($json);
        while ($i < $len && ctype_space($json[$i])) {
            $i++;
        }
        if ($i >= $len) {
            return null;
        }

        $start = $i;
        $c = $json[$i];
        if ($c === '{' || $c === '[') {
            $open = $c;
            $close = $c === '{' ? '}' : ']';
            $depth = 0;
            $inString = false;
            $escape = false;
            for (; $i < $len; $i++) {
                $ch = $json[$i];
                if ($inString) {
                    if ($escape) {
                        $escape = false;
                        continue;
                    }
                    if ($ch === '\\') {
                        $escape = true;
                        continue;
                    }
                    if ($ch === '"') {
                        $inString = false;
                    }
                    continue;
                }
                if ($ch === '"') {
                    $inString = true;
                    continue;
                }
                if ($ch === $open) {
                    $depth++;
                } elseif ($ch === $close) {
                    $depth--;
                    if ($depth === 0) {
                        $i++;
                        break;
                    }
                }
            }
        } elseif ($c === '"') {
            $i++;
            while ($i < $len) {
                $ch = $json[$i];
                if ($ch === '\\') {
                    $i += 2;
                    continue;
                }
                if ($ch === '"') {
                    $i++;
                    break;
                }
                $i++;
            }
        } else {
            while ($i < $len && ! in_array($json[$i], [',', '}', ']'], true)) {
                $i++;
            }
        }

        return substr($json, 0, $start).$newValueJson.substr($json, $i);
    }

    /**
     * Migrate legacy single-string fields to locale maps.
     */
    private function normalizeLocalized(array $settings): array
    {
        if (isset($settings['announcement']['message']) && is_string($settings['announcement']['message'])) {
            $settings['announcement']['message'] = [
                'en' => $settings['announcement']['message'],
                'ar' => '',
            ];
        }

        if (isset($settings['sale_badge']['text']) && is_string($settings['sale_badge']['text'])) {
            $settings['sale_badge']['text'] = [
                'en' => $settings['sale_badge']['text'],
                'ar' => '',
            ];
        }

        if (isset($settings['reward_points']['name']) && is_string($settings['reward_points']['name'])) {
            $settings['reward_points']['name'] = [
                'en' => $settings['reward_points']['name'],
                'ar' => '',
            ];
        }

        return $settings;
    }

    public function save(int $businessId, array $settings): StorefrontSetting
    {
        $merged = array_replace_recursive($this->defaults(), $settings);

        // Numeric lists must replace wholesale — array_replace_recursive cannot clear rows.
        if (array_key_exists('payment_icons', $settings)) {
            $merged['payment_icons'] = $this->normalizePaymentIcons($settings['payment_icons']);
        }

        if (array_key_exists('cod_allowed_emails', $settings)) {
            $merged['cod_allowed_emails'] = CodEligibility::normalizeEmails($settings['cod_allowed_emails']);
        }

        if (array_key_exists('digital', $settings)) {
            $digitalIn = is_array($settings['digital']) ? $settings['digital'] : [];
            // Preserve FAQ / WhatsApp when a partial digital payload omits them.
            if (! array_key_exists('pdp_faqs', $digitalIn)) {
                $digitalIn['pdp_faqs'] = $this->getRaw($businessId)['digital']['pdp_faqs']
                    ?? $this->defaultDigitalPdpFaqs();
            }
            if (! array_key_exists('ask_whatsapp', $digitalIn)) {
                $digitalIn['ask_whatsapp'] = $this->getRaw($businessId)['digital']['ask_whatsapp'] ?? '';
            }
            $merged = $this->withNormalizedDigital($merged, ['digital' => $digitalIn]);
        } else {
            $existingDigital = $this->getRaw($businessId)['digital'] ?? null;
            $merged = $this->withNormalizedDigital(
                $merged,
                is_array($existingDigital) ? ['digital' => $existingDigital] : []
            );
        }

        if (array_key_exists('about_team', $settings)) {
            $merged['about_team'] = $this->normalizeAboutTeam($settings['about_team']);
        } else {
            $existingTeam = $this->getRaw($businessId)['about_team'] ?? null;
            $merged['about_team'] = is_array($existingTeam)
                ? $this->normalizeAboutTeam($existingTeam)
                : $this->defaultAboutTeam();
        }

        if (array_key_exists('favicon', $settings)) {
            $merged['favicon'] = $this->normalizeFavicon($settings['favicon']);
        } else {
            $existingFavicon = $this->getRaw($businessId)['favicon'] ?? null;
            $merged['favicon'] = $this->normalizeFavicon(
                is_array($existingFavicon) ? $existingFavicon : $this->defaults()['favicon']
            );
        }

        if (array_key_exists('logo', $settings)) {
            $merged['logo'] = $this->normalizeLogo($settings['logo']);
        } else {
            $existingLogo = $this->getRaw($businessId)['logo'] ?? null;
            $merged['logo'] = $this->normalizeLogo(
                is_array($existingLogo) ? $existingLogo : $this->defaults()['logo']
            );
        }

        if (array_key_exists('logo_mobile', $settings)) {
            $merged['logo_mobile'] = $this->normalizeLogo($settings['logo_mobile']);
        } else {
            $existingLogoMobile = $this->getRaw($businessId)['logo_mobile'] ?? null;
            $merged['logo_mobile'] = $this->normalizeLogo(
                is_array($existingLogoMobile) ? $existingLogoMobile : $this->defaults()['logo_mobile']
            );
        }

        if (array_key_exists('shop_menu', $settings)) {
            $merged['shop_menu'] = $this->normalizeShopMenu($settings['shop_menu']);
        } else {
            $existingShopMenu = $this->getRaw($businessId)['shop_menu'] ?? null;
            $merged['shop_menu'] = $this->normalizeShopMenu(
                is_array($existingShopMenu) ? $existingShopMenu : $this->defaults()['shop_menu']
            );
        }

        if (array_key_exists('footer', $settings)) {
            $merged['footer'] = $this->normalizeFooter($settings['footer']);
        } else {
            // Main form always posts footer when the Footer tab is present; if omitted, keep existing.
            $existingFooter = $this->getRaw($businessId)['footer'] ?? null;
            $merged['footer'] = $this->normalizeFooter(
                is_array($existingFooter) ? $existingFooter : $this->defaultFooter()
            );
        }

        if (array_key_exists('banners', $settings)) {
            $merged['banners'] = $this->normalizeBanners($settings['banners']);
        }

        if (array_key_exists('homepage_sections', $settings)) {
            $merged['homepage_sections'] = $this->homepageSections()->normalizeSections(
                $settings['homepage_sections'],
                $businessId
            );
        } else {
            // Main settings form does not post homepage_sections (saved via dedicated AJAX).
            // Preserve existing rows — do not reseed defaults from an empty merge.
            $existing = $this->getRaw($businessId);
            $merged['homepage_sections'] = is_array($existing['homepage_sections'] ?? null)
                ? $existing['homepage_sections']
                : [];
            $merged = $this->homepageSections()->ensureSections($merged);
        }

        if (! empty($settings['gateway']['api_key'])) {
            $merged['gateway']['api_key'] = Crypt::encryptString($settings['gateway']['api_key']);
        } else {
            $existing = $this->getRaw($businessId);
            $merged['gateway']['api_key'] = $existing['gateway']['api_key'] ?? null;
        }

        if (! empty($settings['gateway']['fawry']['security_key'])) {
            $merged['gateway']['fawry']['security_key'] = Crypt::encryptString($settings['gateway']['fawry']['security_key']);
        } else {
            $existing = $existing ?? $this->getRaw($businessId);
            $merged['gateway']['fawry']['security_key'] = $existing['gateway']['fawry']['security_key'] ?? null;
        }

        foreach (['test_api_password', 'live_api_password'] as $geideaSecret) {
            if (! empty($settings['gateway']['geidea'][$geideaSecret])) {
                // Unwrap nested Crypt payloads before re-encrypting once (import/re-save loops).
                $merged['gateway']['geidea'][$geideaSecret] = Crypt::encryptString(
                    $this->unwrapEncryptedString((string) $settings['gateway']['geidea'][$geideaSecret])
                );
            } else {
                $existing = $existing ?? $this->getRaw($businessId);
                $merged['gateway']['geidea'][$geideaSecret] = $existing['gateway']['geidea'][$geideaSecret] ?? null;
            }
        }

        if (! empty($settings['turnstile']['secret_key'])) {
            // Unwrap nested Crypt payloads before re-encrypting once (import/re-save loops).
            $merged['turnstile']['secret_key'] = Crypt::encryptString(
                $this->unwrapEncryptedString((string) $settings['turnstile']['secret_key'])
            );
        } else {
            $existing = $existing ?? $this->getRaw($businessId);
            $merged['turnstile']['secret_key'] = $existing['turnstile']['secret_key'] ?? null;
        }

        if (! empty($settings['couriers']['bosta']['api_key'])) {
            $merged['couriers']['bosta']['api_key'] = Crypt::encryptString($settings['couriers']['bosta']['api_key']);
        } else {
            $existing = $existing ?? $this->getRaw($businessId);
            $merged['couriers']['bosta']['api_key'] = $existing['couriers']['bosta']['api_key'] ?? null;
        }

        $existing = $existing ?? $this->getRaw($businessId);
        $merged['newsletter'] = $this->mergeNewsletterSecrets(
            $merged['newsletter'] ?? [],
            $settings['newsletter'] ?? [],
            $existing['newsletter'] ?? []
        );

        $this->stripInlineSvgFromArray($merged);

        // Write via raw JSON string to avoid Eloquent cast allocating a second huge copy.
        $payload = json_encode($merged, JSON_UNESCAPED_UNICODE);
        if (! is_string($payload)) {
            throw new \RuntimeException('Could not encode storefront settings.');
        }
        $this->writeValueJsonString($businessId, $payload);

        $row = StorefrontSetting::where('business_id', $businessId)->first()
            ?? StorefrontSetting::make(['business_id' => $businessId, 'value' => $merged]);

        $this->syncSellingLocations($businessId, $merged['selling_location_ids'] ?? []);
        self::forgetCache($businessId);

        // Zoning tree depends on API key / staging — refresh on courier save.
        try {
            app(\App\Services\Storefront\Shipping\Carriers\BostaApiClient::class)
                ->flushZoningCache($businessId);
        } catch (\Throwable $e) {
            // Ignore if container cannot resolve during early boot/tests.
        }

        return $row;
    }

    public function getSellingLocationIds(int $businessId): array
    {
        $ids = $this->get($businessId)['selling_location_ids'] ?? [];

        return array_values(array_filter(array_map('intval', (array) $ids)));
    }

    /** Envelope format marker for JSON import/export. */
    public const EXPORT_FORMAT = 'storefront_settings';

    /** Current export schema version. */
    public const EXPORT_VERSION = 1;

    /**
     * Build a downloadable JSON envelope for storefront settings.
     * Secrets are redacted (never leave the server as ciphertext or plaintext).
     *
     * @return array{format: string, version: int, exported_at: string, settings: array<string, mixed>}
     */
    public function exportEnvelope(int $businessId): array
    {
        $settings = $this->redactSecretsForExport($this->get($businessId));

        return [
            'format' => self::EXPORT_FORMAT,
            'version' => self::EXPORT_VERSION,
            'exported_at' => now()->toIso8601String(),
            'settings' => $settings,
        ];
    }

    /**
     * Import settings from an export envelope or a raw settings object.
     * Blank/missing secrets preserve existing encrypted values via save().
     *
     * @param  array<string, mixed>  $payload
     * @return array{imported_keys: list<string>}
     *
     * @throws \InvalidArgumentException
     */
    public function importFromPayload(int $businessId, array $payload): array
    {
        $settings = $this->extractImportSettings($payload);
        $settings = $this->sanitizeImportSettings($businessId, $settings);

        if ($settings === []) {
            throw new \InvalidArgumentException('Import file contains no recognized storefront settings.');
        }

        $this->save($businessId, $settings);

        return [
            'imported_keys' => array_keys($settings),
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function redactSecretsForExport(array $settings): array
    {
        foreach ($this->secretPaths() as $path) {
            $this->setNestedValue($settings, $path, null);
        }

        return $settings;
    }

    /**
     * @return list<list<string>>
     */
    private function secretPaths(): array
    {
        return [
            ['gateway', 'api_key'],
            ['gateway', 'fawry', 'security_key'],
            ['gateway', 'geidea', 'test_api_password'],
            ['gateway', 'geidea', 'live_api_password'],
            ['turnstile', 'secret_key'],
            ['couriers', 'bosta', 'api_key'],
            ['newsletter', 'mailchimp', 'api_key'],
            ['newsletter', 'mailerlite', 'api_token'],
            ['newsletter', 'aweber', 'access_token'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function extractImportSettings(array $payload): array
    {
        // Full envelope from exportEnvelope().
        if (isset($payload['settings']) && is_array($payload['settings'])) {
            $format = $payload['format'] ?? null;
            if ($format !== null && $format !== self::EXPORT_FORMAT) {
                throw new \InvalidArgumentException('Unrecognized import format.');
            }

            $version = $payload['version'] ?? null;
            if ($version !== null && (int) $version > self::EXPORT_VERSION) {
                throw new \InvalidArgumentException(
                    'Import file version '.((int) $version).' is newer than this app supports ('.self::EXPORT_VERSION.').'
                );
            }

            return $payload['settings'];
        }

        // Raw settings object (keys match defaults()).
        $knownKeys = array_keys($this->defaults());
        $hasKnown = false;
        foreach ($knownKeys as $key) {
            if (array_key_exists($key, $payload)) {
                $hasKnown = true;
                break;
            }
        }

        if (! $hasKnown) {
            throw new \InvalidArgumentException('Import file is not a storefront settings export.');
        }

        return $payload;
    }

    /**
     * Keep only known top-level keys; drop secrets that are empty placeholders;
     * filter location IDs to this business.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function sanitizeImportSettings(int $businessId, array $settings): array
    {
        $allowed = array_flip(array_keys($this->defaults()));
        $clean = [];

        foreach ($settings as $key => $value) {
            if (! is_string($key) || ! isset($allowed[$key])) {
                continue;
            }
            $clean[$key] = $value;
        }

        // Empty secret placeholders must not overwrite existing encrypted values.
        foreach ($this->secretPaths() as $path) {
            $current = $this->getNestedValue($clean, $path);
            if ($current === null || $current === '') {
                $this->unsetNestedValue($clean, $path);
            }
        }

        if (array_key_exists('selling_location_ids', $clean)) {
            $validIds = BusinessLocation::where('business_id', $businessId)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $validLookup = array_flip($validIds);
            $clean['selling_location_ids'] = array_values(array_filter(
                array_map('intval', (array) $clean['selling_location_ids']),
                fn (int $id) => isset($validLookup[$id])
            ));
        }

        if (array_key_exists('default_fulfillment_location_id', $clean)) {
            $fulfillmentId = $clean['default_fulfillment_location_id'];
            if ($fulfillmentId !== null && $fulfillmentId !== '') {
                $fulfillmentId = (int) $fulfillmentId;
                $belongs = BusinessLocation::where('business_id', $businessId)
                    ->where('id', $fulfillmentId)
                    ->exists();
                $clean['default_fulfillment_location_id'] = $belongs ? $fulfillmentId : null;
            } else {
                $clean['default_fulfillment_location_id'] = null;
            }
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $path
     */
    private function getNestedValue(array $data, array $path): mixed
    {
        $cursor = $data;
        foreach ($path as $segment) {
            if (! is_array($cursor) || ! array_key_exists($segment, $cursor)) {
                return null;
            }
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $path
     */
    private function setNestedValue(array &$data, array $path, mixed $value): void
    {
        $cursor = &$data;
        $last = array_pop($path);
        foreach ($path as $segment) {
            if (! isset($cursor[$segment]) || ! is_array($cursor[$segment])) {
                $cursor[$segment] = [];
            }
            $cursor = &$cursor[$segment];
        }
        $cursor[$last] = $value;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $path
     */
    private function unsetNestedValue(array &$data, array $path): void
    {
        $cursor = &$data;
        $last = array_pop($path);
        foreach ($path as $segment) {
            if (! isset($cursor[$segment]) || ! is_array($cursor[$segment])) {
                return;
            }
            $cursor = &$cursor[$segment];
        }
        unset($cursor[$last]);
    }

    public function decryptGatewayApiKey(array $settings): ?string
    {
        $key = $settings['gateway']['api_key'] ?? null;
        if (empty($key)) {
            return null;
        }

        try {
            return Crypt::decryptString($key);
        } catch (\Throwable) {
            return $key;
        }
    }

    public function decryptFawrySecurityKey(array $settings): ?string
    {
        $key = $settings['gateway']['fawry']['security_key'] ?? null;
        if (empty($key)) {
            return $this->decryptGatewayApiKey($settings);
        }

        try {
            return Crypt::decryptString($key);
        } catch (\Throwable) {
            return $key;
        }
    }

    public function decryptTurnstileSecretKey(array $settings): ?string
    {
        $key = $settings['turnstile']['secret_key'] ?? null;
        if (empty($key)) {
            return null;
        }

        $plain = $this->unwrapEncryptedString((string) $key);

        return $plain !== '' ? $plain : null;
    }

    /**
     * Laravel Crypt payloads are base64 JSON starting with eyJpdiI. Nested encrypt
     * (save → export → save) leaves a ciphertext that decrypts to another ciphertext;
     * unwrap until the value is plaintext or decrypt fails.
     */
    private function unwrapEncryptedString(string $value): string
    {
        $current = $value;
        for ($i = 0; $i < 5; $i++) {
            if (! str_starts_with($current, 'eyJpdiI')) {
                break;
            }
            try {
                $current = Crypt::decryptString($current);
            } catch (\Throwable) {
                break;
            }
        }

        return $current;
    }

    /**
     * Return newsletter settings with provider secrets decrypted (for outbound API calls).
     *
     * @param  array<string, mixed>  $newsletter
     * @return array<string, mixed>
     */
    public function withDecryptedNewsletterSecrets(array $newsletter): array
    {
        foreach (['mailchimp' => 'api_key', 'mailerlite' => 'api_token', 'aweber' => 'access_token'] as $provider => $secretField) {
            $raw = $newsletter[$provider][$secretField] ?? null;
            if (empty($raw)) {
                $newsletter[$provider][$secretField] = null;
                continue;
            }
            try {
                $newsletter[$provider][$secretField] = Crypt::decryptString($raw);
            } catch (\Throwable) {
                $newsletter[$provider][$secretField] = $raw;
            }
        }

        return $newsletter;
    }

    /**
     * Ensure known object/array settings keys are arrays after lean/scrub (lean may replace a
     * giant object with "" which would break array_replace_recursive merges).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function coerceStructuredSettingsKeys(array $data): array
    {
        $objectKeys = [
            'newsletter', 'gateway', 'shipping', 'couriers', 'digital', 'turnstile',
            'promo_codes', 'announcement', 'sale_badge', 'reward_points', 'social',
            'contact', 'catalog', 'theme', 'footer', 'favicon', 'logo', 'logo_mobile', 'shop_menu',
        ];
        $defaults = $this->defaults();
        foreach ($objectKeys as $key) {
            if (! isset($data[$key]) || ! is_array($data[$key])) {
                $data[$key] = $defaults[$key] ?? [];
            }
        }
        foreach (['homepage_sections', 'banners', 'payment_icons', 'about_team', 'selling_location_ids', 'cod_allowed_emails'] as $key) {
            if (! isset($data[$key]) || ! is_array($data[$key])) {
                $data[$key] = $defaults[$key] ?? [];
            }
        }

        return $data;
    }

    /**
     * Encrypt new newsletter secrets; keep existing when form fields are blank.
     *
     * @param  array<string, mixed>  $merged
     * @param  array<string, mixed>  $incoming
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    private function mergeNewsletterSecrets(array $merged, array $incoming, array $existing): array
    {
        $secretPaths = [
            ['mailchimp', 'api_key'],
            ['mailerlite', 'api_token'],
            ['aweber', 'access_token'],
        ];

        foreach ($secretPaths as [$provider, $field]) {
            $newValue = $incoming[$provider][$field] ?? null;
            if (! empty($newValue)) {
                $str = (string) $newValue;
                // Hard cap — prevents multi‑MB junk (e.g. pasted SVG) from being encrypted into settings.
                if (strlen($str) > 4096) {
                    Log::warning('storefront.newsletter.secret_rejected_too_large', [
                        'provider' => $provider,
                        'field' => $field,
                        'bytes' => strlen($str),
                    ]);
                    $merged[$provider][$field] = $existing[$provider][$field] ?? null;
                } else {
                    $merged[$provider][$field] = Crypt::encryptString($str);
                }
            } else {
                $existingVal = $existing[$provider][$field] ?? null;
                if (is_string($existingVal) && strlen($existingVal) > 20_000) {
                    Log::warning('storefront.newsletter.existing_secret_dropped_too_large', [
                        'provider' => $provider,
                        'field' => $field,
                        'bytes' => strlen($existingVal),
                    ]);
                    $merged[$provider][$field] = null;
                } else {
                    $merged[$provider][$field] = $existingVal;
                }
            }
        }

        return $merged;
    }

    /**
     * Replace only the footer menus. `save()` merges onto code defaults, so a partial
     * payload there would reset every other setting; this keeps the stored blob intact.
     *
     * @return array{contact_title: array{en: string, ar: string}, columns: list<array<string, mixed>>}
     */
    public function saveFooter(int $businessId, array $footer): array
    {
        $normalized = $this->normalizeFooter($footer);
        $stored = $this->getRaw($businessId);
        $stored['footer'] = $normalized;

        $payload = json_encode($stored, JSON_UNESCAPED_UNICODE);
        if (! is_string($payload)) {
            throw new \RuntimeException('Could not encode storefront settings.');
        }
        $this->writeValueJsonString($businessId, $payload);
        self::forgetCache($businessId);

        return $normalized;
    }

    private function getRaw(int $businessId): array
    {
        // Intentionally bypasses cache so secret-merge paths see the latest DB row.
        return $this->loadSettingsArray($businessId);
    }

    private function homepageSections(): HomepageSectionService
    {
        return app(HomepageSectionService::class);
    }

    /**
     * Default footer: contact title + 3 link columns (Customer / About Us / Quick Links).
     *
     * @return array{contact_title: array{en: string, ar: string}, columns: list<array<string, mixed>>}
     */
    public function defaultFooter(): array
    {
        return [
            'contact_title' => [
                'en' => 'Contact Info',
                'ar' => 'معلومات التواصل',
            ],
            // Feature-gated links (/custom-bundle, /sell-to-us) are injected into Shop at present time.
            'columns' => [
                [
                    'id' => 'col_shop',
                    'title' => ['en' => 'Shop', 'ar' => 'تسوق'],
                    'links' => [
                        ['id' => 'lnk_gifts', 'label' => ['en' => 'Gift Cards', 'ar' => 'بطاقات الهدايا'], 'url' => '/gift-cards'],
                        ['id' => 'lnk_search', 'label' => ['en' => 'Search', 'ar' => 'بحث'], 'url' => '/search'],
                    ],
                ],
                [
                    'id' => 'col_account',
                    'title' => ['en' => 'My Account', 'ar' => 'حسابي'],
                    'links' => [
                        ['id' => 'lnk_account', 'label' => ['en' => 'My Account', 'ar' => 'حسابي'], 'url' => '/account'],
                        ['id' => 'lnk_orders', 'label' => ['en' => 'My Orders', 'ar' => 'طلباتي'], 'url' => '/account/orders'],
                        ['id' => 'lnk_wishlist', 'label' => ['en' => 'Wish List', 'ar' => 'المفضلة'], 'url' => '/wishlist'],
                        ['id' => 'lnk_delete_account', 'label' => ['en' => 'Delete Account', 'ar' => 'حذف الحساب'], 'url' => '/delete-account'],
                    ],
                ],
                [
                    'id' => 'col_help',
                    'title' => ['en' => 'Help', 'ar' => 'المساعدة'],
                    'links' => [
                        ['id' => 'lnk_faq', 'label' => ['en' => 'FAQs', 'ar' => 'الأسئلة الشائعة'], 'url' => '/faq'],
                        ['id' => 'lnk_contact', 'label' => ['en' => 'Contact Us', 'ar' => 'اتصل بنا'], 'url' => '/contact'],
                        ['id' => 'lnk_track_order', 'label' => ['en' => 'Track Order', 'ar' => 'تتبع الطلب'], 'url' => '/track-order'],
                        ['id' => 'lnk_returns', 'label' => ['en' => 'Return Policy', 'ar' => 'سياسة الإرجاع'], 'url' => '/return-policy'],
                    ],
                ],
                [
                    'id' => 'col_company',
                    'title' => ['en' => 'Company', 'ar' => 'الشركة'],
                    'links' => [
                        ['id' => 'lnk_company', 'label' => ['en' => 'About Us', 'ar' => 'من نحن'], 'url' => '/about'],
                        ['id' => 'lnk_stores', 'label' => ['en' => 'Our Stores', 'ar' => 'فروعنا'], 'url' => '/stores'],
                        ['id' => 'lnk_terms', 'label' => ['en' => 'Terms of Service', 'ar' => 'الشروط والأحكام'], 'url' => '/terms-and-conditions'],
                        ['id' => 'lnk_privacy', 'label' => ['en' => 'Privacy Policy', 'ar' => 'سياسة الخصوصية'], 'url' => '/privacy-policy'],
                    ],
                ],
            ],
        ];
    }

    /**
     * Ensure the account column exposes /delete-account (App Store / privacy compliance).
     * No-op when the link already exists by id or URL.
     *
     * @param  array{contact_title: array{en: string, ar: string}, columns: list<array<string, mixed>>}  $footer
     * @return array{contact_title: array{en: string, ar: string}, columns: list<array<string, mixed>>}
     */
    public function ensureDeleteAccountFooterLink(array $footer): array
    {
        return $this->ensureFooterLinkInColumn(
            $footer,
            'lnk_delete_account',
            '/delete-account',
            ['en' => 'Delete Account', 'ar' => 'حذف الحساب'],
            ['col_account', 'col_customer']
        );
    }

    /**
     * Ensure the Shop column exposes /custom-bundle when the feature is enabled.
     *
     * @param  array{contact_title: array{en: string, ar: string}, columns: list<array<string, mixed>>}  $footer
     * @return array{contact_title: array{en: string, ar: string}, columns: list<array<string, mixed>>}
     */
    public function ensureCustomBundleFooterLink(array $footer): array
    {
        if (! config('storefront.custom_bundle.enabled')) {
            return $footer;
        }

        return $this->ensureFooterLinkInColumn(
            $footer,
            'lnk_custom_bundle',
            '/custom-bundle',
            ['en' => 'Build Your Bundle', 'ar' => 'اصنع باقتك'],
            ['col_shop', 'col_customer']
        );
    }

    /**
     * Ensure the Shop column exposes /sell-to-us when trade-in is enabled.
     *
     * @param  array{contact_title: array{en: string, ar: string}, columns: list<array<string, mixed>>}  $footer
     * @return array{contact_title: array{en: string, ar: string}, columns: list<array<string, mixed>>}
     */
    public function ensureSellToUsFooterLink(array $footer): array
    {
        if (! config('storefront.sell_to_us.enabled')) {
            return $footer;
        }

        return $this->ensureFooterLinkInColumn(
            $footer,
            'lnk_sell_to_us',
            '/sell-to-us',
            ['en' => 'Sell to Us', 'ar' => 'بع لنا'],
            ['col_shop', 'col_customer']
        );
    }

    /**
     * Ensure the Help column exposes FAQs (moved out of main nav).
     *
     * @param  array{contact_title: array{en: string, ar: string}, columns: list<array<string, mixed>>}  $footer
     * @return array{contact_title: array{en: string, ar: string}, columns: list<array<string, mixed>>}
     */
    public function ensureFaqsQuickLink(array $footer): array
    {
        return $this->ensureFooterLinkInColumn(
            $footer,
            'lnk_faq',
            '/faq',
            ['en' => 'FAQs', 'ar' => 'الأسئلة الشائعة'],
            ['col_help', 'col_quick'],
            true
        );
    }

    /**
     * Drop links to feature-gated pages whose module is off (avoids footer 404s).
     *
     * @param  array{contact_title: array{en: string, ar: string}, columns: list<array<string, mixed>>}  $footer
     * @return array{contact_title: array{en: string, ar: string}, columns: list<array<string, mixed>>}
     */
    public function stripDisabledFeatureFooterLinks(array $footer): array
    {
        $disabled = [];
        if (! config('storefront.custom_bundle.enabled')) {
            $disabled[] = '/custom-bundle';
        }
        if (! config('storefront.sell_to_us.enabled')) {
            $disabled[] = '/sell-to-us';
        }
        if ($disabled === []) {
            return $footer;
        }

        foreach ($footer['columns'] as $i => $col) {
            if (! is_array($col)) {
                continue;
            }
            $footer['columns'][$i]['links'] = array_values(array_filter(
                $col['links'] ?? [],
                fn ($link) => ! is_array($link)
                    || ! in_array($this->footerUrlKey((string) ($link['url'] ?? '')), $disabled, true)
            ));
        }

        return $footer;
    }

    /**
     * Add a footer link when missing anywhere (by id or URL). Targets the first existing
     * column id in `$columnIds` (new ids first, legacy ids as fallback), else the last column.
     *
     * @param  array{contact_title: array{en: string, ar: string}, columns: list<array<string, mixed>>}  $footer
     * @param  array{en: string, ar: string}  $label
     * @param  list<string>  $columnIds
     * @return array{contact_title: array{en: string, ar: string}, columns: list<array<string, mixed>>}
     */
    private function ensureFooterLinkInColumn(
        array $footer,
        string $linkId,
        string $url,
        array $label,
        array $columnIds,
        bool $prepend = false
    ): array {
        $urlKey = $this->footerUrlKey($url);
        foreach ($footer['columns'] as $col) {
            foreach (is_array($col) ? ($col['links'] ?? []) : [] as $link) {
                if (! is_array($link)) {
                    continue;
                }
                if ((string) ($link['id'] ?? '') === $linkId
                    || $this->footerUrlKey((string) ($link['url'] ?? '')) === $urlKey) {
                    return $footer;
                }
            }
        }

        $targetIndex = null;
        foreach ($columnIds as $wanted) {
            foreach ($footer['columns'] as $i => $col) {
                if (is_array($col) && ($col['id'] ?? '') === $wanted) {
                    $targetIndex = $i;
                    break 2;
                }
            }
        }
        $targetIndex ??= count($footer['columns']) - 1;

        if ($targetIndex < 0 || ! is_array($footer['columns'][$targetIndex] ?? null)) {
            return $footer;
        }

        $links = array_values($footer['columns'][$targetIndex]['links'] ?? []);
        // Keep within normalizeFooter's per-column cap.
        if (count($links) >= self::FOOTER_MAX_LINKS) {
            array_pop($links);
        }
        $newLink = ['id' => $linkId, 'label' => $label, 'url' => $url];
        if ($prepend) {
            array_unshift($links, $newLink);
        } else {
            $links[] = $newLink;
        }
        $footer['columns'][$targetIndex]['links'] = $links;

        return $footer;
    }

    /**
     * Comparable form of a footer URL (case/trailing-slash insensitive) for dedupe.
     */
    private function footerUrlKey(string $url): string
    {
        $key = strtolower(trim($url));

        return $key === '/' ? $key : rtrim($key, '/');
    }

    /**
     * Normalize footer menus for persistence (max 4 columns, 12 links each).
     * Links repeating an earlier URL anywhere in the footer are dropped.
     *
     * @param  mixed  $footer
     * @return array{contact_title: array{en: string, ar: string}, columns: list<array<string, mixed>>}
     */
    public function normalizeFooter($footer): array
    {
        $defaults = $this->defaultFooter();
        if (! is_array($footer)) {
            return $defaults;
        }

        $contactTitle = $footer['contact_title'] ?? null;
        if (is_string($contactTitle)) {
            $contactTitle = ['en' => $contactTitle, 'ar' => ''];
        }
        if (! is_array($contactTitle)) {
            $contactTitle = $defaults['contact_title'];
        }

        $columnsIn = $footer['columns'] ?? [];
        if (! is_array($columnsIn)) {
            $columnsIn = [];
        }

        $columns = [];
        $seenUrls = [];
        foreach (array_slice(array_values($columnsIn), 0, self::FOOTER_MAX_COLUMNS) as $col) {
            if (! is_array($col)) {
                continue;
            }
            $title = $col['title'] ?? null;
            if (is_string($title)) {
                $title = ['en' => $title, 'ar' => ''];
            }
            if (! is_array($title)) {
                $title = ['en' => '', 'ar' => ''];
            }
            $titleEn = mb_substr(trim((string) ($title['en'] ?? '')), 0, 80);
            $titleAr = mb_substr(trim((string) ($title['ar'] ?? '')), 0, 80);

            $linksIn = $col['links'] ?? [];
            if (! is_array($linksIn)) {
                $linksIn = [];
            }

            $links = [];
            foreach (array_slice(array_values($linksIn), 0, self::FOOTER_MAX_LINKS) as $link) {
                if (! is_array($link)) {
                    continue;
                }
                $label = $link['label'] ?? null;
                if (is_string($label)) {
                    $label = ['en' => $label, 'ar' => ''];
                }
                if (! is_array($label)) {
                    $label = ['en' => '', 'ar' => ''];
                }
                $labelEn = mb_substr(trim((string) ($label['en'] ?? '')), 0, 80);
                $labelAr = mb_substr(trim((string) ($label['ar'] ?? '')), 0, 80);
                $url = mb_substr(trim((string) ($link['url'] ?? '')), 0, 500);
                if ($labelEn === '' && $labelAr === '' && $url === '') {
                    continue;
                }
                if ($url === '') {
                    continue;
                }
                $urlKey = $this->footerUrlKey($url);
                if (isset($seenUrls[$urlKey])) {
                    continue;
                }
                $seenUrls[$urlKey] = true;
                $linkId = trim((string) ($link['id'] ?? ''));
                if ($linkId === '' || strlen($linkId) > 40) {
                    $linkId = 'lnk_'.substr(md5($labelEn.'|'.$url.uniqid('', true)), 0, 12);
                }
                $links[] = [
                    'id' => $linkId,
                    'label' => ['en' => $labelEn !== '' ? $labelEn : $url, 'ar' => $labelAr],
                    'url' => $url,
                ];
            }

            if ($titleEn === '' && $titleAr === '' && $links === []) {
                continue;
            }

            $colId = trim((string) ($col['id'] ?? ''));
            if ($colId === '' || strlen($colId) > 40) {
                $colId = 'col_'.substr(md5($titleEn.uniqid('', true)), 0, 12);
            }

            $columns[] = [
                'id' => $colId,
                'title' => [
                    'en' => $titleEn !== '' ? $titleEn : 'Menu',
                    'ar' => $titleAr,
                ],
                'links' => $links,
            ];
        }

        if ($columns === []) {
            $columns = $defaults['columns'];
        }

        return [
            'contact_title' => [
                'en' => mb_substr(trim((string) ($contactTitle['en'] ?? '')), 0, 80) ?: $defaults['contact_title']['en'],
                'ar' => mb_substr(trim((string) ($contactTitle['ar'] ?? '')), 0, 80),
            ],
            'columns' => $columns,
        ];
    }

    /**
     * Normalize favicon row: uploaded filename under storefront_favicon/ and/or external URL.
     *
     * @param  mixed  $favicon
     * @return array{image: string|null, url: string}
     */
    public function normalizeFavicon($favicon): array
    {
        if (! is_array($favicon)) {
            return ['image' => null, 'url' => ''];
        }

        $image = basename(trim((string) ($favicon['image'] ?? '')));
        $url = trim((string) ($favicon['url'] ?? ''));
        if ($image !== '') {
            return ['image' => $image, 'url' => ''];
        }
        if ($url !== '' && preg_match('#^(https?:)?//#i', $url)) {
            return ['image' => null, 'url' => mb_substr($url, 0, 500)];
        }
        if ($url !== '' && str_starts_with($url, '/')) {
            return ['image' => null, 'url' => mb_substr($url, 0, 500)];
        }

        return ['image' => null, 'url' => ''];
    }

    /**
     * Absolute public URL for the configured storefront favicon, or null to use site default.
     */
    public function faviconPublicUrl(?array $favicon): ?string
    {
        $row = $this->normalizeFavicon($favicon);
        if (! empty($row['image'])) {
            return asset('uploads/storefront_favicon/'.$row['image']);
        }
        $url = trim((string) ($row['url'] ?? ''));
        if ($url === '') {
            return null;
        }
        if (str_starts_with($url, '//')) {
            return 'https:'.$url;
        }

        return $url;
    }

    /**
     * Normalize header logo row: uploaded filename under storefront_logo/ and/or external URL.
     *
     * @param  mixed  $logo
     * @return array{image: string|null, url: string}
     */
    public function normalizeLogo($logo): array
    {
        // Same shape as favicon (upload wins over URL).
        return $this->normalizeFavicon($logo);
    }

    /**
     * Absolute public URL for the storefront header logo override, or null to fall back to POS business logo.
     */
    public function logoPublicUrl(?array $logo): ?string
    {
        $row = $this->normalizeLogo($logo);
        if (! empty($row['image'])) {
            return asset('uploads/storefront_logo/'.$row['image']);
        }
        $url = trim((string) ($row['url'] ?? ''));
        if ($url === '') {
            return null;
        }
        if (str_starts_with($url, '//')) {
            return 'https:'.$url;
        }

        return $url;
    }

    /**
     * Max nesting depth for Shop menu Physical tree (1 = root items).
     */
    public const SHOP_MENU_MAX_DEPTH = 5;

    /**
     * Normalize Shop mega Physical column builder tree.
     *
     * @param  mixed  $shopMenu
     * @return array{physical: list<array<string, mixed>>}
     */
    public function normalizeShopMenu($shopMenu): array
    {
        if (! is_array($shopMenu)) {
            return ['physical' => []];
        }

        return [
            'physical' => $this->normalizeShopMenuPhysical($shopMenu['physical'] ?? []),
        ];
    }

    /**
     * @param  mixed  $items
     * @return list<array<string, mixed>>
     */
    public function normalizeShopMenuPhysical($items): array
    {
        if (! is_array($items)) {
            return [];
        }

        $out = [];
        $seenIds = [];
        foreach (array_slice(array_values($items), 0, 40) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $normalized = $this->normalizeShopMenuNode($row, $seenIds, 1);
            if ($normalized !== null) {
                $out[] = $normalized;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, true>  $seenIds
     * @return array<string, mixed>|null
     */
    private function normalizeShopMenuNode(array $row, array &$seenIds, int $depth): ?array
    {
        if ($depth > self::SHOP_MENU_MAX_DEPTH) {
            return null;
        }

        $type = strtolower(trim((string) ($row['type'] ?? 'link')));
        $id = trim((string) ($row['id'] ?? ''));
        if ($id === '' || isset($seenIds[$id])) {
            $id = 'sm_'.bin2hex(random_bytes(4));
        }
        $seenIds[$id] = true;

        $label = [
            'en' => mb_substr(trim((string) (is_array($row['label'] ?? null) ? ($row['label']['en'] ?? '') : ($row['label_en'] ?? ''))), 0, 80),
            'ar' => mb_substr(trim((string) (is_array($row['label'] ?? null) ? ($row['label']['ar'] ?? '') : ($row['label_ar'] ?? ''))), 0, 80),
        ];

        if ($type === 'group') {
            if ($label['en'] === '' && $label['ar'] === '') {
                return null;
            }
            $children = [];
            // Deeper than max: only allow link leaves under the deepest group.
            $childDepth = $depth + 1;
            foreach (array_slice(array_values($row['children'] ?? []), 0, 30) as $child) {
                if (! is_array($child)) {
                    continue;
                }
                if ($childDepth > self::SHOP_MENU_MAX_DEPTH) {
                    // Force link-only at the leaf depth.
                    $childType = strtolower(trim((string) ($child['type'] ?? 'link')));
                    if ($childType !== 'link') {
                        continue;
                    }
                    $normalizedChild = $this->normalizeShopMenuNode($child, $seenIds, self::SHOP_MENU_MAX_DEPTH);
                } else {
                    $normalizedChild = $this->normalizeShopMenuNode($child, $seenIds, $childDepth);
                }
                if ($normalizedChild !== null) {
                    $children[] = $normalizedChild;
                }
            }

            return [
                'id' => $id,
                'type' => 'group',
                'label' => $label,
                'children' => $children,
            ];
        }

        $categoryId = (int) ($row['category_id'] ?? 0);
        if ($categoryId <= 0) {
            return null;
        }

        return [
            'id' => $id,
            'type' => 'link',
            'category_id' => $categoryId,
            'label' => $label,
        ];
    }

    /**
     * Normalize payment icon rows for persistence.
     * Each row: label + either uploaded filename (image) or external url.
     *
     * @param  mixed  $icons
     * @return array<int, array{label: string, image: string|null, url: string}>
     */
    public function normalizePaymentIcons($icons): array
    {
        if (! is_array($icons)) {
            return [];
        }

        $normalized = [];
        foreach ($icons as $row) {
            if (! is_array($row)) {
                continue;
            }

            $label = trim((string) ($row['label'] ?? ''));
            $image = trim((string) ($row['image'] ?? ''));
            $url = trim((string) ($row['url'] ?? ''));

            if ($label === '' && $image === '' && $url === '') {
                continue;
            }

            if ($label === '') {
                $label = $image !== '' ? pathinfo($image, PATHINFO_FILENAME) : 'Payment';
            }

            $normalized[] = [
                'label' => mb_substr($label, 0, 80),
                'image' => $image !== '' ? $image : null,
                'url' => $image === '' ? mb_substr($url, 0, 500) : '',
            ];
        }

        return array_values($normalized);
    }

    /**
     * Absolute public URL for a stored payment icon row.
     */
    public function paymentIconPublicUrl(array $row): ?string
    {
        $image = trim((string) ($row['image'] ?? ''));
        if ($image !== '') {
            return asset('uploads/storefront_payment_icons/'.$image);
        }

        $url = trim((string) ($row['url'] ?? ''));
        if ($url === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }

        // Allow relative paths under /uploads or site root.
        if (str_starts_with($url, '/')) {
            return url($url);
        }

        return asset($url);
    }

    /**
     * Default About page team matching gamesspoteg.com/about-us (photos added in settings).
     *
     * @return list<array<string, mixed>>
     */
    public function defaultAboutTeam(): array
    {
        return [
            [
                'name' => 'Mahmud Mustafa',
                'role' => ['en' => 'CEO - Founder', 'ar' => 'المؤسس والمدير التنفيذي'],
                'image' => null,
                'url' => '',
                'social' => $this->emptyAboutTeamSocial(),
            ],
            [
                'name' => 'Ahmed Mohamed',
                'role' => ['en' => 'Technical support', 'ar' => 'الدعم الفني'],
                'image' => null,
                'url' => '',
                'social' => $this->emptyAboutTeamSocial(),
            ],
            [
                'name' => 'Hesham Nour',
                'role' => ['en' => 'Customer support manger', 'ar' => 'مدير خدمة العملاء'],
                'image' => null,
                'url' => '',
                'social' => $this->emptyAboutTeamSocial(),
            ],
            [
                'name' => 'Ahmed Yasser',
                'role' => ['en' => 'DOF Manager', 'ar' => 'مدير DOF'],
                'image' => null,
                'url' => '',
                'social' => $this->emptyAboutTeamSocial(),
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public function aboutTeamSocialKeys(): array
    {
        return ['facebook', 'instagram', 'x', 'youtube', 'tiktok', 'linkedin', 'behance'];
    }

    /**
     * @return array<string, string>
     */
    private function emptyAboutTeamSocial(): array
    {
        return array_fill_keys($this->aboutTeamSocialKeys(), '');
    }

    /**
     * Digits-only WhatsApp destination (8–15). Empty/invalid → empty string for storage.
     */
    public function normalizeWhatsAppDigits(?string $raw): string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw) ?? '';
        if ($digits === '' || ! preg_match('/^[0-9]{8,15}$/', $digits)) {
            return '';
        }

        return $digits;
    }

    /**
     * Sigma-style digital PDP FAQ defaults (plain text EN/AR).
     *
     * @return list<array{question: array{en: string, ar: string}, answer: array{en: string, ar: string}}>
     */
    public function defaultDigitalPdpFaqs(): array
    {
        return [
            [
                'question' => [
                    'en' => 'What are Digital Games?',
                    'ar' => 'ما هي الألعاب الرقمية؟',
                ],
                'answer' => [
                    'en' => 'Digital games are PlayStation titles delivered online after payment—no physical disc. You receive account credentials to play on your console.',
                    'ar' => 'الألعاب الرقمية هي عناوين بلاي ستيشن تُسلَّم عبر الإنترنت بعد الدفع دون قرص فعلي. تستلم بيانات حساب للعب على جهازك.',
                ],
            ],
            [
                'question' => [
                    'en' => 'Digital vs CD games?',
                    'ar' => 'الفرق بين الألعاب الرقمية وأقراص CD؟',
                ],
                'answer' => [
                    'en' => 'CD/disc games are physical media you can resell or lend. Digital games here are account access delivered electronically after checkout.',
                    'ar' => 'ألعاب الأقراص وسائط فعلية يمكن إعادة بيعها أو إعارتها. الألعاب الرقمية هنا وصول عبر حساب يُسلَّم إلكترونيًا بعد إتمام الطلب.',
                ],
            ],
            [
                'question' => [
                    'en' => 'Full / Primary / Secondary?',
                    'ar' => 'ما الفرق بين Full و Primary و Secondary؟',
                ],
                'answer' => [
                    'en' => 'Primary is the main account with full privileges on one console. Secondary is a shared second account with some limits. Choose the offer that matches how you play.',
                    'ar' => 'الحساب الأساسي (Primary) هو الحساب الرئيسي بصلاحيات كاملة على جهاز واحد. الثانوي (Secondary) حساب مشارك بحدود معينة. اختر العرض المناسب لطريقة لعبك.',
                ],
            ],
            [
                'question' => [
                    'en' => 'How do I receive my Digital Game?',
                    'ar' => 'كيف أستلم لعبتي الرقمية؟',
                ],
                'answer' => [
                    'en' => 'After payment, credentials appear on your order page and by email when customer delivery is enabled. Keep them private and do not share them.',
                    'ar' => 'بعد الدفع تظهر بيانات الدخول في صفحة طلبك وبالبريد عند تفعيل التسليم للعميل. احتفظ بها لنفسك ولا تشاركها.',
                ],
            ],
            [
                'question' => [
                    'en' => 'Guarantee on Digital Games?',
                    'ar' => 'هل هناك ضمان على الألعاب الرقمية؟',
                ],
                'answer' => [
                    'en' => 'We stand behind working credentials as delivered. Contact Games Spot support if login fails and we will help resolve it.',
                    'ar' => 'نضمن صلاحية بيانات الدخول كما سُلِّمت. تواصل مع دعم Games Spot إذا فشل تسجيل الدخول وسنساعدك على الحل.',
                ],
            ],
            [
                'question' => [
                    'en' => 'How can I pay?',
                    'ar' => 'كيف يمكنني الدفع؟',
                ],
                'answer' => [
                    'en' => 'Pay online at checkout or choose cash on delivery where available. Visit our stores for in-person help—see the Stores page for locations.',
                    'ar' => 'ادفع عبر الإنترنت عند الدفع أو اختر الدفع عند الاستلام إن كان متاحًا. زُر فروعنا للمساعدة—راجع صفحة الفروع للعناوين.',
                ],
            ],
        ];
    }

    /**
     * Cap and plain-text normalize digital PDP FAQ rows.
     *
     * @param  mixed  $rows
     * @return list<array{question: array{en: string, ar: string}, answer: array{en: string, ar: string}}>
     */
    public function normalizeDigitalPdpFaqs($rows): array
    {
        if (! is_array($rows)) {
            return $this->defaultDigitalPdpFaqs();
        }

        $out = [];
        foreach (array_slice(array_values($rows), 0, 20) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $question = $this->localizedPlainTextPair($row['question'] ?? null, $row['question_en'] ?? null, $row['question_ar'] ?? null, 200);
            $answer = $this->localizedPlainTextPair($row['answer'] ?? null, $row['answer_en'] ?? null, $row['answer_ar'] ?? null, 2000);
            if ($question['en'] === '' && $question['ar'] === '' && $answer['en'] === '' && $answer['ar'] === '') {
                continue;
            }
            $out[] = [
                'question' => $question,
                'answer' => $answer,
            ];
        }

        return $out !== [] ? $out : $this->defaultDigitalPdpFaqs();
    }

    /**
     * @param  mixed  $map
     * @param  mixed  $enFlat
     * @param  mixed  $arFlat
     * @return array{en: string, ar: string}
     */
    private function localizedPlainTextPair($map, $enFlat, $arFlat, int $maxLen): array
    {
        $en = '';
        $ar = '';
        if (is_array($map)) {
            $en = (string) ($map['en'] ?? '');
            $ar = (string) ($map['ar'] ?? '');
        } elseif (is_string($map) && $map !== '') {
            $en = $map;
        }
        if ($en === '' && is_string($enFlat)) {
            $en = $enFlat;
        }
        if ($ar === '' && is_string($arFlat)) {
            $ar = $arFlat;
        }

        return [
            'en' => $this->plainTextField($en, $maxLen),
            'ar' => $this->plainTextField($ar, $maxLen),
        ];
    }

    private function plainTextField(string $value, int $maxLen): string
    {
        $clean = strip_tags($value);
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $clean) ?? $clean;
        $clean = trim(preg_replace('/\s+/u', ' ', $clean) ?? $clean);

        return mb_substr($clean, 0, $maxLen);
    }

    /**
     * Normalize digital.ask_whatsapp + digital.pdp_faqs after recursive merge.
     *
     * @param  array<string, mixed>  $merged
     * @param  array<string, mixed>  $source  Settings slice that may contain digital.*
     * @return array<string, mixed>
     */
    private function withNormalizedDigital(array $merged, array $source): array
    {
        $digital = is_array($merged['digital'] ?? null) ? $merged['digital'] : $this->defaults()['digital'];
        $sourceDigital = is_array($source['digital'] ?? null) ? $source['digital'] : [];

        $digital['ask_whatsapp'] = $this->normalizeWhatsAppDigits(
            (string) ($sourceDigital['ask_whatsapp'] ?? $digital['ask_whatsapp'] ?? '')
        );

        if (array_key_exists('pdp_faqs', $sourceDigital)) {
            $digital['pdp_faqs'] = $this->normalizeDigitalPdpFaqs($sourceDigital['pdp_faqs']);
        } else {
            $digital['pdp_faqs'] = $this->normalizeDigitalPdpFaqs($digital['pdp_faqs'] ?? null);
        }

        $merged['digital'] = $digital;

        return $merged;
    }

    /**
     * @param  mixed  $rows
     * @return list<array<string, mixed>>
     */
    public function normalizeAboutTeam($rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        $normalized = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $name = trim((string) ($row['name'] ?? ''));
            $role = $row['role'] ?? [];
            if (is_string($role)) {
                $role = ['en' => $role, 'ar' => ''];
            }
            $roleEn = trim((string) ($role['en'] ?? ''));
            $roleAr = trim((string) ($role['ar'] ?? ''));
            $image = trim((string) ($row['image'] ?? ''));
            $url = trim((string) ($row['url'] ?? ''));
            $socialIn = is_array($row['social'] ?? null) ? $row['social'] : [];
            $social = [];
            foreach ($this->aboutTeamSocialKeys() as $key) {
                $social[$key] = mb_substr(trim((string) ($socialIn[$key] ?? '')), 0, 500);
            }

            if ($name === '' && $roleEn === '' && $image === '' && $url === '') {
                continue;
            }

            $normalized[] = [
                'name' => mb_substr($name !== '' ? $name : 'Team', 0, 80),
                'role' => [
                    'en' => mb_substr($roleEn, 0, 80),
                    'ar' => mb_substr($roleAr, 0, 80),
                ],
                'image' => $image !== '' ? basename($image) : null,
                'url' => $image === '' ? mb_substr($url, 0, 500) : '',
                'social' => $social,
            ];

            if (count($normalized) >= 12) {
                break;
            }
        }

        return $normalized;
    }

    public function aboutTeamImagePublicUrl(array $row): ?string
    {
        $image = trim((string) ($row['image'] ?? ''));
        if ($image !== '') {
            return asset('uploads/storefront_about_team/'.basename($image));
        }

        $url = trim((string) ($row['url'] ?? ''));
        if ($url === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }

        if (str_starts_with($url, '/')) {
            return url($url);
        }

        return asset($url);
    }

    /**
     * Normalize promotional banner rows for persistence.
     *
     * @param  mixed  $banners
     * @return array<int, array{id: string, placement: string, category_slug: string, title: array{en: string, ar: string}, link: string, image: string|null, url: string, enabled: bool, sort_order: int}>
     */
    public function normalizeBanners($banners): array
    {
        if (! is_array($banners)) {
            return [];
        }

        $normalized = [];
        foreach ($banners as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $image = trim((string) ($row['image'] ?? ''));
            $url = trim((string) ($row['url'] ?? ''));
            $titleEn = trim((string) (is_array($row['title'] ?? null) ? ($row['title']['en'] ?? '') : ($row['title_en'] ?? '')));
            $titleAr = trim((string) (is_array($row['title'] ?? null) ? ($row['title']['ar'] ?? '') : ($row['title_ar'] ?? '')));
            $link = trim((string) ($row['link'] ?? ''));
            $placement = ($row['placement'] ?? 'home') === 'category' ? 'category' : 'home';
            $categorySlug = trim((string) ($row['category_slug'] ?? ''));
            $enabled = filter_var($row['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $sortOrder = (int) ($row['sort_order'] ?? $index);
            $id = trim((string) ($row['id'] ?? ''));
            if ($id === '') {
                $id = 'bn_'.bin2hex(random_bytes(4));
            }

            if ($image === '' && $url === '') {
                continue;
            }

            if ($placement === 'category' && $categorySlug === '') {
                continue;
            }

            $normalized[] = [
                'id' => mb_substr($id, 0, 40),
                'placement' => $placement,
                'category_slug' => $placement === 'category' ? mb_substr($categorySlug, 0, 191) : '',
                'title' => [
                    'en' => mb_substr($titleEn, 0, 120),
                    'ar' => mb_substr($titleAr, 0, 120),
                ],
                'link' => mb_substr($link, 0, 500),
                'image' => $image !== '' ? $image : null,
                'url' => $image === '' ? mb_substr($url, 0, 500) : '',
                'enabled' => $enabled,
                'sort_order' => $sortOrder,
            ];
        }

        usort($normalized, fn ($a, $b) => $a['sort_order'] <=> $b['sort_order']);

        return array_values($normalized);
    }

    /**
     * Absolute public URL for a stored banner image row.
     */
    public function bannerPublicUrl(array $row): ?string
    {
        $image = trim((string) ($row['image'] ?? ''));
        if ($image !== '') {
            return asset('uploads/storefront_banners/'.$image);
        }

        $url = trim((string) ($row['url'] ?? ''));
        if ($url === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }

        if (str_starts_with($url, '/')) {
            return url($url);
        }

        return asset($url);
    }

    /**
     * Sync sells_online flags on business_locations from the settings selection.
     */
    private function syncSellingLocations(int $businessId, array $locationIds): void
    {
        $locationIds = array_map('intval', $locationIds);

        BusinessLocation::where('business_id', $businessId)
            ->update(['sells_online' => false]);

        if (! empty($locationIds)) {
            BusinessLocation::where('business_id', $businessId)
                ->whereIn('id', $locationIds)
                ->update(['sells_online' => true]);
        }
    }
}

/** Shared Storefront API types (subset used by the mobile app). */

export type ContentLocale = "en" | "ar";

export interface ApiEnvelope<T> {
  success: true;
  data: T;
  meta?: Record<string, unknown>;
}

export interface ApiErrorBody {
  success: false;
  message: string;
  errors?: Record<string, string[]>;
}

export interface AuthContact {
  id: number;
  first_name?: string;
  last_name?: string;
  name?: string;
  email?: string;
  mobile?: string;
  email_verified?: boolean;
  delete_requested?: boolean;
  address_line_1?: string;
  address_line_2?: string;
  country?: string;
  state?: string;
  city?: string;
  zip_code?: string;
  avatar_url?: string | null;
  /** On the COD allowlist: keeps Cash on Delivery when it is off store-wide (verified email only). */
  cod_allowed?: boolean;
}

export interface AuthSession {
  token: string;
  token_type?: string;
  contact: AuthContact;
}

/** `GET /settings` → `about.team` (role localized by the API). */
export interface AboutTeamMember {
  name: string;
  role?: string;
  image_url?: string | null;
  social?: Record<string, string>;
}

export interface StoreSettings {
  business_name?: string;
  maintenance_mode?: boolean;
  cod_enabled?: boolean;
  theme?: { accent_color?: string };
  online_payments?: {
    enabled?: boolean;
    provider?: string;
    label?: string;
    region?: string | null;
    environment?: string | null;
  };
  digital?: {
    enabled?: boolean;
    primary_product_id?: number;
    ask_whatsapp?: string | null;
    pdp_faqs?: Array<{ question: string; answer: string }>;
  };
  contact?: {
    phone?: string | null;
    whatsapp?: string | null;
    email_encoded?: string | null;
  };
  promo_codes?: {
    enabled_at_checkout?: boolean;
    allow_stacking?: boolean;
  };
  reward_points?: { enabled?: boolean; name?: string };
  couriers?: { bosta?: { enabled?: boolean } };
  turnstile?: { enabled?: boolean; site_key?: string };
  sale_badge?: { text?: string };
  catalog?: { show_availability_on_cards?: boolean };
  repair?: { lookup_enabled?: boolean; lookup_by_mobile?: boolean };
  support_chat?: { enabled?: boolean };
  custom_bundle?: {
    enabled?: boolean;
    min_items?: number;
    max_items?: number;
  };
  sell_to_us?: { enabled?: boolean };
  community?: { enabled?: boolean };
  request_product?: { enabled?: boolean };
  newsletter?: { enabled?: boolean };
  about?: { team?: AboutTeamMember[] };
  /**
   * Shop mega Physical column (locale-resolved). Empty → app falls back to category filter.
   */
  shop_menu?: {
    physical?: ShopMenuPhysicalItem[];
  };
  /** Env-driven OAuth flags (never secrets). */
  social_login?: {
    google_enabled?: boolean;
    facebook_enabled?: boolean;
  };
  banners?: Array<{
    id?: string | number;
    placement?: string;
    title?: string;
    link?: string;
    image_url?: string;
    category_slug?: string;
  }>;
  [key: string]: unknown;
}

/** Catalog autocomplete / digital search scope (`GET /search?type=`). */
export type CatalogSearchType = "products" | "games" | "gift_cards";

export interface SearchHit {
  id: number;
  name: string;
  slug?: string | null;
  price: number;
  image_url?: string | null;
  variation_name?: string | null;
  kind?: "product" | "game" | "gift_card";
  href?: string | null;
  platform?: string | null;
}

export interface ProductSummary {
  id: number;
  name: string;
  slug: string | null;
  image_url?: string | null;
  /** Catalog list price (Storefront API). */
  price?: number;
  compare_at_price?: number | null;
  on_sale?: boolean;
  sale_percent?: number;
  /** Legacy / detail aliases kept for safety. */
  price_inc_tax?: number;
  storefront_sale_price_inc_tax?: number | null;
  in_stock?: boolean;
  variation_id?: number | null;
  variation_name?: string | null;
  has_options?: boolean;
  brand?: { id?: number; name?: string; slug?: string };
  rating_average?: number;
  rating_count?: number;
  rating?: { average?: number; count?: number };
}

export interface HomepageHeroCta {
  type: "product" | "category" | "game" | "path";
  id: number | null;
  slug: string | null;
  platform: string | null;
  href: string;
  label?: string | null;
}

export interface HomepageHeroSlide {
  id: string;
  image_url: string;
  /** Optional mobile crop; Expo prefers this, else `image_url`. */
  image_mobile_url?: string | null;
  /** Structured Shop now target; null/omit hides the button. */
  cta?: HomepageHeroCta | null;
  /** @deprecated Prefer `cta` — kept as alias for one release. */
  href?: string | null;
  kicker?: string;
  title?: string;
}

export interface HomepagePromoTile {
  id: string;
  image_url: string;
  href: string;
  label?: string;
  game_id?: number;
  platform?: "4" | "5" | string;
}

export interface HomepageCategoryShelf {
  id?: number | string;
  name?: string;
  slug?: string;
  heading?: string;
  banner_image_url?: string | null;
  banner_fg_image_url?: string | null;
  banner_kicker?: string | null;
  banner_text?: string | null;
  button_text?: string | null;
  banner_link?: string;
  view_more_path?: string;
  view_more_label?: string | null;
}

export interface HomepageTrustBadge {
  id?: string;
  icon_kind?: "image" | "svg";
  icon_url?: string | null;
  icon_color?: string;
  title?: string;
  description?: string;
}

export interface HomepagePromoBanner {
  logo_url?: string | null;
  top_title?: string;
  main_title?: string;
  top_title_color?: string;
  main_title_color?: string;
  background_color?: string;
  border_radius?: number;
  border_color?: string;
  border_thickness?: number;
  min_height?: number;
  image_url?: string | null;
  button?: {
    label?: string;
    link?: string;
    background_color?: string;
    text_color?: string;
    border_radius?: number;
    show_arrow?: boolean;
    arrow_color?: string;
  };
}

export interface SiteBanner {
  id?: string | number;
  placement?: string;
  title?: string;
  link?: string;
  image_url?: string;
  category_slug?: string;
}

export interface ProductDetail extends ProductSummary {
  description?: string | null;
  images?: string[];
  variations?: Array<{
    id: number;
    name?: string;
    price?: number;
    price_inc_tax?: number;
    storefront_sale_price_inc_tax?: number | null;
    in_stock?: boolean;
    qty_available?: number;
    images?: string[];
  }>;
  related_products?: ProductSummary[];
}

export interface Category {
  id: number;
  name: string;
  slug: string;
  image_url?: string | null;
}

/** Locale-resolved Shop mega Physical column item (from GET /settings shop_menu). */
export type ShopMenuPhysicalItem =
  | { type: "link"; label: string; href: string }
  | { type: "group"; label: string; children: ShopMenuPhysicalItem[] };

export interface Brand {
  id: number;
  name: string;
  slug: string;
  image_url?: string | null;
}

export interface HomepageSection {
  id: string | number;
  type: string;
  layout_width?: string;
  settings: Record<string, unknown>;
}

export interface CartItemDigital {
  kind: "game" | "card";
  line_key: string;
  title: string;
  price: number;
  game_id?: number;
  type?: "primary" | "secondary" | "full" | "signin" | "home";
  platform?: "4" | "5" | "xbox";
  card_category_id?: number;
}

export interface CartItem {
  variationId: number;
  productId: number;
  name: string;
  slug?: string;
  imageUrl?: string | null;
  unitPrice: number;
  quantity: number;
  digital?: CartItemDigital;
}

export interface CartApiItem {
  variation_id: number;
  quantity: number;
  unit_price?: number;
  digital?: CartItemDigital;
}

export interface CheckoutOrder {
  id: number;
  storefront_order_id: string;
  order_access_token?: string;
  payment_status?: string;
  payment?: PaymentSession;
  [key: string]: unknown;
}

export interface FawryPaymentSession {
  provider: "fawry" | string;
  sdk_url?: string;
  return_url?: string;
  locale?: string;
  charge?: Record<string, unknown>;
  merchant_code?: string;
  merchant_ref_num?: string;
  signature?: string;
  base_url?: string;
}

export interface GeideaPaymentSession {
  provider: "geidea";
  session_id: string;
  merchant_reference_id?: string;
  sdk_url?: string;
  return_url?: string;
  locale?: string;
  region?: string;
  environment?: string;
  ui_mode?: "modal" | "dropin";
  container_id?: string;
}

export type PaymentSession = FawryPaymentSession | GeideaPaymentSession;

export interface PhoneCountry {
  name_en: string;
  name_ar?: string;
  dial_code: string;
  flag?: string;
  country_code?: string;
  validation_pattern?: string;
}

export interface AccountOrder {
  id: number;
  invoice_no?: string;
  storefront_order_id?: string;
  final_total?: number;
  payment_status?: string;
  status?: string;
  shipping_status?: string;
  created_at?: string;
  transaction_date?: string;
  invoice_print_url?: string | null;
  /** Server decides whether the full total can still be paid through the gateway. */
  can_pay_online?: boolean;
}

/** Guest track-order lookup result (safe subset). */
export interface TrackedOrder {
  id: number;
  invoice_no?: string | null;
  storefront_order_id?: string | null;
  status?: string | null;
  payment_status?: string | null;
  shipping_status?: string | null;
  shipping_carrier?: string | null;
  shipping_tracking_number?: string | null;
  shipping_tracking_url?: string | null;
  final_total?: number | string | null;
  transaction_date?: string | null;
  lines?: Array<{ product_name?: string | null; quantity?: number }>;
}

export type CommunityPostType = "tournament" | "event" | "news";

export type CommunityRegistrationMode = "off" | "internal" | "external";

export interface CommunityPostLocation {
  id: number;
  name: string;
}

export interface CommunityPostMediaItem {
  kind: "image" | "video" | string;
  url: string;
  caption: string | null;
}

export interface CommunityPostSummary {
  id: number;
  type: CommunityPostType;
  slug: string;
  title: string;
  excerpt?: string;
  cover_url?: string | null;
  starts_at?: string | null;
  ends_at?: string | null;
  published_at?: string | null;
  is_featured?: boolean;
  game_title?: string | null;
  prize_pool?: string | null;
  entry_fee?: string | null;
  available_spots?: number | null;
  registration_mode?: CommunityRegistrationMode;
  registration_open?: boolean;
  winner?: string | null;
  location?: CommunityPostLocation | null;
}

export interface CommunityPostDetail extends CommunityPostSummary {
  body?: string;
  rules?: string;
  results?: string;
  highlights?: string;
  recap?: string;
  registration_details?: string | null;
  registration_url?: string | null;
  media?: CommunityPostMediaItem[];
  related_posts?: CommunityPostSummary[];
}

export interface RequestProductMeta {
  enabled: boolean;
  platforms: Array<{ id: string; label: string }>;
}

export interface CustomBundleMeta {
  enabled: boolean;
  min_items: number;
  max_items: number;
  platforms: Array<{ id: string; label: string }>;
  tabs: Array<{ id: string; label: string }>;
}

export interface SellToUsMeta {
  enabled: boolean;
  types: Array<{ id: string; label: string }>;
  cities: Array<{ id: string; label: string }>;
  platforms: Array<{ id: string; label: string }>;
  device_models: Array<{ id: string; label: string }>;
  storage_options: Array<{ id: string; label: string }>;
  conditions: Array<{ id: string; label: string }>;
  purchased_from_us: {
    invoice_required_when_yes: boolean;
    verify_required_when_yes: boolean;
  };
  max_photos: number;
  max_photo_kb: number;
}

export type SellToUsType = "account" | "disc" | "device";

export interface SellToUsVerifyResult {
  valid: boolean;
  order: {
    id: number;
    invoice_no: string | null;
    storefront_order_id: string | null;
    final_total: number | null;
    created_at: string | null;
  } | null;
}

export interface SellToUsRequestResult {
  id: number;
  type: SellToUsType;
  status: string;
}

export interface AccountOrderLine {
  product_id: number;
  variation_id: number;
  product_name?: string | null;
  variation_name?: string | null;
  name?: string;
  slug?: string | null;
  image_url?: string | null;
  quantity: number;
  unit_price_inc_tax?: number;
  line_total?: number;
  /** Present for Accounts-synced digital products so buy-again keeps fulfillment meta. */
  digital?: CartItemDigital | null;
}

export interface AccountOrderDetail extends AccountOrder {
  lines?: AccountOrderLine[];
  shipping_tracking_number?: string | null;
  shipping_tracking_url?: string | null;
  digital_deliveries?: Array<{
    kind?: string;
    title?: string;
    account_email?: string;
    account_password?: string;
    code?: string;
  }>;
  invoice_print_url?: string | null;
  subtotal?: number;
  shipping_charges?: number;
  discount_amount?: number;
}

export interface DigitalPosSku {
  product_id: number;
  variation_id: number;
  image_url?: string | null;
}

/** Synced per-offer POS products keyed by platform digit, then offer. */
export type DigitalPosOffers = Partial<
  Record<
    "4" | "5" | "xbox",
    Partial<Record<"primary" | "secondary" | "full" | "signin" | "home", DigitalPosSku>>
  >
>;

/** Generated gift card artwork (Accounts `card_art`); only sent when there is no poster. */
export interface DigitalCardArt {
  brand: string;
  brand_label: string;
  value: string;
  country_code: string | null;
  flag_url: string | null;
  logo_url: string | null;
  color: string;
}

/** Brand/country grouping for gift card browsing; `country` is ISO-2, "global" or "other". */
export interface DigitalCardClassification {
  brand: string;
  brand_label: string;
  logo_url: string | null;
  color: string;
  country: string;
  country_label: string;
  flag_url: string | null;
}

/** Gift card category row (`GET /digital/card-categories`). */
export interface DigitalCardCategory {
  id: number;
  name: string;
  price: number | string;
  poster_image?: string | null;
  card_art?: DigitalCardArt | null;
  classification?: DigitalCardClassification | null;
  /** Synced POS product for this category; null falls back to `skus.gift_card`. */
  pos_sku?: DigitalPosSku | null;
}

export interface DigitalSkus {
  primary?: DigitalPosSku | null;
  secondary?: DigitalPosSku | null;
  gift_card?: DigitalPosSku | null;
}

/** Digital games catalog row (`GET /digital/games`). */
export interface DigitalGameSummary {
  id: number;
  title?: string;
  name?: string;
  code?: string;
  product_type?: "game" | "subscription";
  excerpt?: string | null;
  image_url?: string | null;
  primary_price?: number | string | null;
  secondary_price?: number | string | null;
  full_price?: number | string | null;
  signin_price?: number | string | null;
  home_price?: number | string | null;
  primary_status?: boolean | number | null;
  secondary_status?: boolean | number | null;
  full_status?: boolean | number | null;
  signin_status?: boolean | number | null;
  home_status?: boolean | number | null;
  total_primary_stock?: number | string | null;
  total_secondary_stock?: number | string | null;
  total_full_stock?: number | string | null;
  total_signin_stock?: number | string | null;
  total_home_stock?: number | string | null;
  console_family?: "playstation" | "xbox" | string | null;
  rating_average?: number;
  rating_count?: number;
  pos_offers?: DigitalPosOffers;
}

export interface StoreLocation {
  id: number;
  name: string;
  address?: string;
  mobile?: string;
  maps_url?: string;
  latitude?: number;
  longitude?: number;
  enable_pickup?: boolean;
  is_selling_location?: boolean;
}

export interface WishlistPayload {
  items: ProductSummary[];
  count: number;
}

export interface ProductAvailabilityLocation {
  id?: number;
  name: string;
  address?: string;
  in_stock?: boolean;
  qty_available?: number;
}

export interface ProductAvailability {
  product_id?: number;
  variation_id?: number;
  locations: ProductAvailabilityLocation[];
  in_stock_count?: number;
  cod_available?: boolean;
}

export interface ProductReviewItem {
  id: number;
  rating: number;
  title?: string | null;
  body?: string | null;
  author_name?: string | null;
  created_at?: string | null;
  status?: string;
  is_verified_purchase?: boolean;
}

export interface ReviewEligibility {
  can_review: boolean;
  reason?: string | null;
  message?: string | null;
  already_reviewed?: boolean;
}

export interface PaginationMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface AppliedCouponInfo {
  id?: number;
  code: string;
  label?: string;
  type?: string;
  stack_with_reward_points?: boolean;
}

export interface AvailableCouponInfo {
  id: number;
  code: string;
  name: string;
  label: string;
  type: string;
  description: string | null;
  discount_amount: number;
  free_shipping: boolean;
  shipping_savings: number;
  total_savings: number;
}

export interface AvailableCouponsResult {
  coupons: AvailableCouponInfo[];
}

export interface ShippingRate {
  id: string;
  name?: string;
  label?: string;
  title?: string;
  method_type?: string;
  amount?: number;
  price?: number;
  eta_label?: string | null;
  meta?: Record<string, unknown>;
}

export interface GeoCountry {
  code: string;
  name: string;
}

export interface GeoState {
  code: string;
  name: string;
}

export interface BostaDistrict {
  id: string;
  label: string;
  zone: string | null;
}

export interface BostaDistrictsResponse {
  city_code: string | null;
  city_name: string | null;
  districts: BostaDistrict[];
}

export interface CartValidationResult {
  shipping_rate_id?: string;
  available_rates?: ShippingRate[];
  digital_only?: boolean;
  location_id?: number;
  subtotal?: number;
  shipping?: number;
  discount?: number;
  coupon_discount?: number;
  total?: number;
  items?: Array<{
    variation_id: number;
    unit_price?: number;
    quantity?: number;
    in_stock?: boolean;
    name?: string;
    error?: string;
  }>;
  errors?: string[];
  message?: string;
}

export interface SavedCoupon {
  id: number;
  code: string;
  coupon_id?: number | null;
  name?: string | null;
  label?: string | null;
  type?: string | null;
  description?: string | null;
  saved_at?: string | null;
  valid?: boolean;
}

export interface UsedCoupon {
  id: number;
  code?: string | null;
  order_id?: number | null;
  invoice_no?: string | null;
  discount_amount?: number;
  redeemed_at?: string | null;
}

export interface RewardPointsBalance {
  enabled?: boolean;
  name?: string;
  balance?: number;
  points?: number;
  available?: number;
  used?: number;
  expired?: number;
  value?: number;
  max_redeem_points?: number;
  amount_per_point?: number;
  min_redeem_points?: number;
  max_redeem_points_limit?: number;
  min_order_total_for_redeem?: number;
}

export interface RewardPointsValidation {
  is_valid: boolean;
  message: string | null;
  requested_points: number;
  redeem_amount: number;
  available_points: number;
  max_points: number;
  amount_per_point: number;
  min_redeem_points: number;
  max_redeem_points_limit: number;
  min_order_total_for_redeem: number;
  order_total: number;
}

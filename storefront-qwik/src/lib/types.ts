/** Storefront API response envelope. */
export interface ApiEnvelope<T> {
  success: boolean;
  data: T;
  meta: Record<string, unknown>;
}

export interface ApiErrorBody {
  success: false;
  message: string;
  errors: Record<string, string[]>;
}

export interface StoreSettings {
  business_name: string;
  /** Header logo: storefront Appearance when set, else POS business logo. */
  logo_url: string | null;
  /**
   * Optional mobile header logo (viewport ≤1023px).
   * Null when unset — header falls back to `logo_url`.
   */
  logo_mobile_url?: string | null;
  /** POS Business Settings logo (splash / page-transition loader). */
  business_logo_url?: string | null;
  /** Absolute favicon URL from settings, or null for the built-in /favicon.svg. */
  favicon_url?: string | null;
  currency: {
    code: string;
    symbol: string;
    precision: number;
    symbol_placement: "before" | "after";
  };
  contact: {
    phone: string | null;
    /** Base64-encoded business email — decode client-side only (not in SSR mailto/text). */
    email_encoded: string | null;
    whatsapp: string | null;
  };
  social: Record<string, string | null>;
  announcement: {
    message: string;
    link: string;
    enabled: boolean;
  };
  theme: {
    accent_color: string;
  };
  sale_badge: {
    mode: "percent" | "text";
    text: string;
  };
  catalog: {
    /** Out-of-stock listing cards show "Check store availability" when true */
    show_availability_on_cards: boolean;
  };
  cod_enabled: boolean;
  maintenance_mode: boolean;
  online_payments: {
    enabled: boolean;
    provider: string | null;
    label: string | null;
    region?: string | null;
    environment?: string | null;
  };
  reward_points: {
    enabled: boolean;
    name: string;
  };
  promo_codes: {
    enabled_at_checkout: boolean;
    allow_stacking: boolean;
  };
  /** Footer payment method icons from storefront settings. */
  payment_icons: Array<{
    label: string;
    icon_url: string;
  }>;
  /** About page team cards from storefront settings. */
  about?: {
    team: Array<{
      name: string;
      role: string;
      image_url: string | null;
      social: Record<string, string>;
    }>;
  };
  /** Editable footer menus (locale-resolved titles/labels). */
  footer?: {
    contact_title: string;
    columns: Array<{
      id: string;
      title: string;
      links: Array<{ id: string; label: string; url: string }>;
    }>;
  };
  /**
   * Shop mega Physical column from Storefront Settings → Shop menu.
   * Empty array means clients fall back to automatic category filtering.
   */
  shop_menu?: {
    physical: ShopMenuPhysicalItem[];
  };
  /** Homepage / category promotional banners. */
  banners: PromoBanner[];
  newsletter: {
    enabled: boolean;
  };
  turnstile: {
    enabled: boolean;
    site_key: string | null;
  };
  /** Courier integrations available at checkout (public flags only). */
  couriers: {
    bosta: {
      enabled: boolean;
    };
  };
  /** Public repair status lookup flags. */
  repair: {
    lookup_enabled: boolean;
    lookup_by_mobile: boolean;
  };
  /** Digital games / gift cards catalog (Accounts-backed). */
  digital?: {
    enabled: boolean;
    /** Digits-only WhatsApp for PDP ask CTA (may fall back to contact.whatsapp). */
    ask_whatsapp?: string | null;
    /** Locale-resolved FAQ rows for the digital PDP. */
    pdp_faqs?: Array<{ question: string; answer: string }>;
  };
  /** OAuth social login flags (env-driven; not contact social links). */
  social_login?: {
    google_enabled: boolean;
    facebook_enabled: boolean;
  };
  support_chat?: {
    enabled: boolean;
  };
  /** Physical custom-bundle builder (env STOREFRONT_CUSTOM_BUNDLE). */
  custom_bundle?: {
    enabled: boolean;
    min_items?: number;
    max_items?: number;
  };
  /** Sell to us / trade-in (env STOREFRONT_SELL_TO_US). */
  sell_to_us?: {
    enabled: boolean;
  };
  community?: {
    enabled: boolean;
  };
  request_product?: {
    enabled: boolean;
  };
  locales: string[];
}

export interface PromoBanner {
  id: string;
  placement: "home" | "category";
  category_slug: string | null;
  title: string;
  link: string;
  image_url: string;
}

/** GET /homepage section row (enabled only). */
export interface HomepageSection {
  id: string;
  type: string;
  /** Boxed = site content width; full = viewport width with side margins. */
  layout_width?: "boxed" | "full";
  settings: Record<string, unknown>;
}

export interface HomepageHeroCta {
  type: "product" | "category" | "game" | "path";
  id: number | null;
  slug: string | null;
  platform: string | null;
  href: string;
  label: string | null;
}

export interface HomepageHeroSlide {
  id: string;
  image_url: string;
  /** Optional mobile crop (≤1023px). Null/empty → use `image_url`. */
  image_mobile_url?: string | null;
  /** Structured Shop now target; null/omit hides the button. */
  cta?: HomepageHeroCta | null;
  /** @deprecated Prefer `cta.href` — kept as alias for one release. */
  href?: string | null;
  kicker: string;
  title: string;
}

export interface HomepagePromoTile {
  id: string;
  image_url: string;
  href: string;
  label: string;
  game_id?: number;
  platform?: "4" | "5" | string;
}

/** Compositional promo banner from GET /homepage `promo_banner` settings. */
export interface HomepagePromoBannerPosition {
  top: string;
  right: string;
  bottom: string;
  left: string;
  width: string;
}

export interface HomepagePromoBanner {
  logo_url: string | null;
  top_title: string;
  main_title: string;
  top_title_color: string;
  main_title_color: string;
  background_color: string;
  border_radius: number;
  border_color: string;
  border_thickness: number;
  min_height: number;
  image_url: string | null;
  image_position: HomepagePromoBannerPosition;
  button: {
    label: string;
    link: string;
    background_color: string;
    text_color: string;
    border_radius: number;
    show_arrow: boolean;
    arrow_color: string;
    position: HomepagePromoBannerPosition;
  };
}

/** Trust / service badge from GET /homepage `trust_badges` settings. */
export interface HomepageTrustBadge {
  id: string;
  icon_kind?: "image" | "svg";
  icon_url: string | null;
  icon_color?: string;
  title: string;
  description: string;
}

/** Homepage shelf from GET /categories/homepage-shelves (POS category fields). */
export interface HomepageCategoryShelf {
  id: number;
  name: string;
  slug: string;
  heading: string;
  /** Full-bleed banner background. */
  banner_image_url: string | null;
  /** Product / hero image between title and CTA. */
  banner_fg_image_url: string | null;
  banner_kicker: string | null;
  banner_text: string | null;
  button_text: string | null;
  banner_link: string;
  view_more_path: string;
  view_more_label: string | null;
}

export interface StoreLocation {
  id: number;
  name: string;
  address: string;
  phone: string | null;
  /** Base64-encoded location email — decode client-side only (not in SSR mailto/text). */
  email_encoded: string | null;
  enable_pickup: boolean;
  /** True when the location is in storefront selling_location_ids (catalog / pickup). */
  is_selling_location?: boolean;
  latitude: number | null;
  longitude: number | null;
  maps_url: string | null;
}

export interface Category {
  id: number;
  name: string;
  slug: string | null;
  image_url?: string | null;
  sub_categories?: Category[];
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

export type CatalogSearchType = "products" | "games" | "gift_cards";

export interface SearchHit {
  id: number;
  name: string;
  slug: string | null;
  price: number;
  image_url: string | null;
  variation_name?: string | null;
  kind?: "product" | "game" | "gift_card";
  href?: string | null;
  platform?: string | null;
}

export interface ProductSummary {
  id: number;
  slug: string | null;
  name: string;
  sku: string;
  type: string;
  image_url: string | null;
  variation_id: number | null;
  variation_name: string | null;
  has_options: boolean;
  price: number;
  compare_at_price: number | null;
  on_sale: boolean;
  sale_percent: number;
  in_stock: boolean;
  rating_average?: number;
  rating_count?: number;
}

/** GET /custom-bundle/meta */
export interface CustomBundleMeta {
  enabled: boolean;
  min_items: number;
  max_items: number;
  platforms: Array<{ id: string; label: string }>;
  tabs: Array<{ id: string; label: string }>;
}

/** GET /sell-to-us/meta */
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
  photos: Array<{ id: number; url: string; sort_order: number }>;
}

export interface ProductVariation {
  id: number;
  name: string;
  sub_sku: string;
  price: number;
  compare_at_price?: number | null;
  on_sale?: boolean;
  sale_percent?: number;
  in_stock: boolean;
  qty_available: number;
  images: string[];
}

export interface ProductDetail {
  id: number;
  slug: string | null;
  name: string;
  sku: string;
  type: string;
  description: string | null;
  brand: { id: number; name: string; slug?: string | null } | null;
  category: { id: number; name: string; slug: string | null } | null;
  images: string[];
  enable_stock: boolean;
  variations: ProductVariation[];
  rating?: { average: number; count: number };
  /** Same category / brand summaries for PDP upsell (catalog ProductSummary shape). */
  related_products?: ProductSummary[];
}

export interface ProductReviewItem {
  id: number;
  rating: number;
  title: string | null;
  body: string;
  is_verified_purchase: boolean;
  author_name: string;
  created_at: string | null;
  moderated_at: string | null;
}

export interface ReviewEligibility {
  can_review: boolean;
  already_reviewed: boolean;
  reason: string | null;
}

export interface ProductsMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface AvailabilityLocation {
  location_id: number;
  name: string;
  address: string;
  phone: string | null;
  in_stock: boolean;
  qty_available: number;
  latitude: number | null;
  longitude: number | null;
  maps_url: string | null;
}

export interface ProductAvailability {
  product_id: number;
  product_name: string;
  variation_id: number;
  variation_name: string;
  in_stock_count: number;
  cod_available: boolean;
  locations: AvailabilityLocation[];
}

export interface CartLine {
  variation_id: number;
  product_id: number;
  name: string;
  variation_name: string;
  quantity: number;
  unit_price: number;
  line_total: number;
  in_stock: boolean;
}

export interface AppliedCouponInfo {
  id: number;
  code: string;
  label: string;
  type: string;
  stack_with_reward_points: boolean;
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

export interface CouponApplyResult {
  coupon: AppliedCouponInfo | null;
  coupons?: AppliedCouponInfo[];
  coupon_id: number | null;
  coupon_discount: number;
  free_shipping: boolean;
  eligible_subtotal: number;
  subtotal: number;
  shipping: number;
  total: number;
  stack_with_reward_points: boolean;
}

export interface ShippingRate {
  id: string;
  method_type: string;
  title: string;
  amount: number;
  eta_label?: string | null;
  meta?: Record<string, unknown>;
}

export interface CartValidation {
  lines: CartLine[];
  subtotal: number;
  shipping: number;
  total: number;
  available_rates?: ShippingRate[];
  shipping_rate?: ShippingRate | null;
  matched_zone_id?: number | null;
  hide_rates_until_address?: boolean;
  /** Soft message when destination has no matching delivery rates (not a hard 422). */
  shipping_notice?: string | null;
  /** True when every cart line is digital (games/gift card) — free digital delivery. */
  digital_only?: boolean;
  /** False when no cart line needs physical shipping (digital and/or "no shipping" class products). */
  shipping_required?: boolean;
  coupon?: AppliedCouponInfo | null;
  coupons?: AppliedCouponInfo[];
  coupon_discount?: number;
  eligible_subtotal?: number;
  stack_with_reward_points?: boolean;
}

export interface CartLineStatus {
  variation_id: number;
  requested_quantity: number;
  max_quantity: number | null;
  unit_price: number;
  name: string;
  variation_name: string;
  available: boolean;
  stock_tracked: boolean;
}

export interface CartInspection {
  line_status: CartLineStatus[];
  lines: CartLine[];
  subtotal: number;
  shipping: number;
  total: number;
  available_rates?: ShippingRate[];
  shipping_rate?: ShippingRate | null;
  matched_zone_id?: number | null;
  coupon?: AppliedCouponInfo | null;
  coupons?: AppliedCouponInfo[];
  coupon_discount?: number;
  eligible_subtotal?: number;
  stack_with_reward_points?: boolean;
}

export interface CheckoutOrder {
  id: number;
  storefront_order_id: string;
  /** Opaque claim required for payment session/return; not an invoice secret. */
  order_access_token?: string;
  invoice_no: string;
  status: string;
  payment_status: string;
  final_total: number;
  transaction_date: string;
  shipping_status: string;
  /** Unpaid storefront order that can be (re)paid through the configured gateway. */
  can_pay_online?: boolean;
  payment?: PaymentSession;
}

export interface FawryChargeItem {
  itemId: string | number;
  description: string;
  quantity: number;
  price: string;
}

export interface FawryPaymentSession {
  provider: "fawry";
  sdk_url: string;
  return_url: string;
  locale: string;
  charge: {
    merchantCode: string;
    merchantRefNum: string;
    customerProfileId: string;
    customerMobile: string;
    customerEmail: string;
    customerName: string;
    chargeItems: FawryChargeItem[];
    paymentExpiry: string;
    returnUrl: string;
    signature: string;
  };
  customer: {
    customerName: string;
    customerMobile: string;
    customerEmail: string;
    customerId: string;
  };
}

export interface GeideaPaymentSession {
  provider: "geidea";
  session_id: string;
  merchant_reference_id?: string;
  sdk_url: string;
  return_url: string;
  locale: string;
  region: string;
  environment: string;
  ui_mode: "modal" | "dropin";
  container_id?: string;
}

export type PaymentSession = FawryPaymentSession | GeideaPaymentSession;

export interface PaymentReturnResult {
  payment_status: string;
  message: string | null;
  order: CheckoutOrder;
  provider_ref_number?: string | null;
  reference_number: string | null;
  fawry_ref_number: string | null;
  payment_method: string | null;
  expiration_time: string | null;
}

export interface CartItemDigital {
  kind: "game" | "card";
  game_id?: number;
  type?: "primary" | "secondary" | "full" | "signin" | "home";
  platform?: "4" | "5" | "xbox";
  card_category_id?: number;
  line_key: string;
  title?: string;
  price?: number;
}

export interface CartItem {
  productId: number;
  variationId: number;
  slug: string | null;
  name: string;
  variationName: string;
  price: number;
  quantity: number;
  imageUrl: string | null;
  /** Accounts digital meta — preserved through checkout for paid allocation. */
  digital?: CartItemDigital;
}

export interface DigitalDelivery {
  kind: "game" | "card";
  line_key: string;
  title: string | null;
  account_email: string | null;
  account_password: string | null;
  code: string | null;
  allocated_at: string | null;
}

export interface DigitalPosSku {
  product_id: number;
  variation_id: number;
  name: string;
  image_url: string | null;
}

export interface DigitalSkus {
  primary: DigitalPosSku | null;
  secondary: DigitalPosSku | null;
  gift_card: DigitalPosSku | null;
}

export interface DigitalGameSummary {
  id: number;
  title: string;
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

export interface AuthContact {
  id: number;
  name: string;
  first_name: string | null;
  last_name: string | null;
  email: string | null;
  mobile: string | null;
  email_verified?: boolean;
  delete_requested?: boolean;
  /** On the admin COD allowlist (only matters while store-wide COD is off). */
  cod_allowed?: boolean;
  address_line_1: string | null;
  address_line_2: string | null;
  city: string | null;
  state: string | null;
  country: string | null;
  zip_code: string | null;
  avatar_url?: string | null;
}

export interface AuthSession {
  contact: AuthContact;
  token: string;
  token_type: string;
}

export interface AccountOrder {
  id: number;
  storefront_order_id: string;
  invoice_no: string;
  status: string;
  payment_status: string;
  final_total: number;
  transaction_date: string;
  shipping_status: string;
  /** Unpaid storefront order that can be (re)paid through the configured gateway. */
  can_pay_online?: boolean;
}

/** Guest track-order lookup result (safe subset, no extra PII). */
export interface TrackedOrder {
  id: number;
  invoice_no: string | null;
  storefront_order_id: string | null;
  status: string | null;
  payment_status: string | null;
  shipping_status: string | null;
  shipping_carrier: string | null;
  shipping_tracking_number: string | null;
  shipping_tracking_url: string | null;
  final_total: number | string | null;
  transaction_date: string | null;
  lines: Array<{ product_name: string | null; quantity: number }>;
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
  excerpt: string;
  cover_url: string | null;
  starts_at: string | null;
  ends_at: string | null;
  published_at: string | null;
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
  body: string;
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

export interface AccountOrderLine {
  product_id: number;
  variation_id: number;
  product_name: string | null;
  variation_name: string | null;
  slug?: string | null;
  image_url?: string | null;
  quantity: number;
  unit_price_inc_tax: number;
  line_total: number;
  /** Present for Accounts-synced digital products so buy-again keeps fulfillment meta. */
  digital?: CartItemDigital | null;
}

export interface OrderShippingAddress {
  address_line_1: string | null;
  address_line_2: string | null;
  city: string | null;
  state: string | null;
  country: string | null;
  zip_code: string | null;
  district_id?: string | null;
  district_label?: string | null;
  formatted: string | null;
}

export interface AccountOrderDetail extends AccountOrder {
  lines: AccountOrderLine[];
  shipping_address: OrderShippingAddress | null;
  /** POS invoice page with auto-print; only when payment_status is paid */
  invoice_print_url: string | null;
  subtotal?: number;
  discount_amount?: number;
  discount_type?: string | null;
  shipping_charges?: number;
  coupon_code?: string | null;
  shipping_method?: string | null;
  shipping_carrier?: string | null;
  shipping_tracking_number?: string | null;
  shipping_tracking_url?: string | null;
  /** Paid + allocated digital secrets only. */
  digital_deliveries?: DigitalDelivery[];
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
  enabled: boolean;
  name: string;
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

export interface WishlistPayload {
  items: ProductSummary[];
  count: number;
}

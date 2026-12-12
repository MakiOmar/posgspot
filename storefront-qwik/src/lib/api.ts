/**
 * Storefront API client for the Laravel POS backend.
 */
import { isServer } from "@builder.io/qwik/build";
import { dispatchAuthSessionExpired } from "./auth-actions";
import type {
  AccountOrder,
  AccountOrderDetail,
  AppliedCouponInfo,
  ApiEnvelope,
  ApiErrorBody,
  AuthContact,
  AuthSession,
  AvailabilityLocation,
  AvailableCouponsResult,
  CartInspection,
  CartValidation,
  Brand,
  Category,
  CheckoutOrder,
  CouponApplyResult,
  CustomBundleMeta,
  PaymentReturnResult,
  PaymentSession,
  ProductAvailability,
  ProductDetail,
  ProductReviewItem,
  ProductSummary,
  ProductsMeta,
  ReviewEligibility,
  RewardPointsBalance,
  RewardPointsValidation,
  SavedCoupon,
  SearchHit,
  SellToUsMeta,
  SellToUsRequestResult,
  SellToUsVerifyResult,
  StoreLocation,
  StoreSettings,
  UsedCoupon,
  WishlistPayload,
} from "./types";
import type { CartApiItem } from "./cart-actions";
import { FORCE_STOREFRONT_MAINTENANCE } from "./config";
import { isForceMaintenanceAllowedApiPath } from "./maintenance-gate";

/** Public POS origin for the browser (CSP, links, client fetches). */
export const API_BASE: string =
  (import.meta.env.PUBLIC_API_BASE as string | undefined)?.replace(/\/$/, "") ||
  "http://localhost:8000";

/**
 * Base URL for storefront API fetches.
 * On SSR, prefer `STOREFRONT_API_BASE_INTERNAL` (e.g. `http://pos:8080` on the
 * Docker network) so Node does not hairpin through Cloudflare and get 403.
 * Browser builds always use `API_BASE`.
 */
export function getApiBase(): string {
  if (isServer && typeof process !== "undefined") {
    const internal = (process.env.STOREFRONT_API_BASE_INTERNAL || "")
      .trim()
      .replace(/\/$/, "");
    if (internal) {
      return internal;
    }
  }
  return API_BASE;
}

const PREFIX = "/api/storefront/v1";

/** SSR reads give up after this so a slow POS fails loaders fast instead of piling up renders. */
const SSR_FETCH_TIMEOUT_MS = 10_000;

function ssrReadTimeoutSignal(method?: string): AbortSignal | undefined {
  if (!isServer || (method && method.toUpperCase() !== "GET")) {
    return undefined;
  }
  return AbortSignal.timeout(SSR_FETCH_TIMEOUT_MS);
}

export class ApiError extends Error {
  constructor(
    public status: number,
    message: string,
    public errors: Record<string, string[]> = {},
  ) {
    super(message);
    this.name = "ApiError";
  }
}

export type FetchResult<T> = { data: T; meta: Record<string, unknown> };

let activeContentLocale = "en";

/** Set the locale sent as X-Content-Locale on storefront API requests. */
export function setActiveContentLocale(locale: string): void {
  if (locale === "en" || locale === "ar") {
    activeContentLocale = locale;
  }
}

export function getActiveContentLocale(): string {
  return activeContentLocale;
}

/** True when the browser could not complete the request (CORS-masked 5xx, offline, abort). */
export function isNetworkFetchError(err: unknown): boolean {
  if (err instanceof ApiError) {
    return err.status === 0 || err.status >= 500;
  }
  if (!(err instanceof Error)) {
    return false;
  }
  const msg = err.message.toLowerCase();
  return (
    err.name === "TypeError" ||
    msg.includes("networkerror") ||
    msg.includes("failed to fetch") ||
    msg.includes("load failed") ||
    msg.includes("network request failed")
  );
}

/** Retry transient network / 5xx failures (e.g. brief POS DB blips). */
export async function withNetworkRetry<T>(
  run: () => Promise<T>,
  attempts = 3,
  delayMs = 400,
): Promise<T> {
  let last: unknown;
  for (let i = 0; i < attempts; i++) {
    try {
      return await run();
    } catch (err) {
      last = err;
      if (!isNetworkFetchError(err) || i === attempts - 1) {
        throw err;
      }
      await new Promise((resolve) => setTimeout(resolve, delayMs * (i + 1)));
    }
  }
  throw last;
}

/** Perform a JSON request against the Storefront API envelope. */
export async function storefrontFetch<T>(
  path: string,
  options: RequestInit = {},
  locale?: string,
): Promise<FetchResult<T>> {
  if (
    FORCE_STOREFRONT_MAINTENANCE &&
    !isForceMaintenanceAllowedApiPath(path)
  ) {
    throw new ApiError(503, "Storefront is under maintenance", {});
  }

  const url = `${getApiBase()}${PREFIX}${path}`;
  const contentLocale = locale ?? activeContentLocale;
  const headers: Record<string, string> = {
    Accept: "application/json",
    "X-Content-Locale": contentLocale,
    ...(options.headers as Record<string, string> | undefined),
  };

  if (options.body && !(options.body instanceof FormData) && !headers["Content-Type"]) {
    headers["Content-Type"] = "application/json";
  }

  let response: Response;
  try {
    response = await fetch(url, {
      credentials: "include",
      ...options,
      headers,
      signal: options.signal ?? ssrReadTimeoutSignal(options.method),
    });
  } catch (err) {
    // Normalize Firefox/Chrome CORS-masked failures into ApiError(0) for callers.
    throw new ApiError(
      0,
      err instanceof Error ? err.message : "Network request failed",
      {},
    );
  }

  const json = (await response.json().catch(() => null)) as ApiEnvelope<T> | ApiErrorBody | null;

  if (!response.ok || !json || !json.success) {
    const err = (json ?? {}) as ApiErrorBody;
    const authHeader = headers.Authorization || headers.authorization;
    const isPublicAuthAttempt =
      path === "/auth/login" ||
      path === "/auth/register" ||
      path.startsWith("/auth/forgot-password") ||
      path.startsWith("/auth/reset-password") ||
      path.startsWith("/auth/social/");
    if (response.status === 401 && authHeader && !isPublicAuthAttempt) {
      dispatchAuthSessionExpired();
    }
    throw new ApiError(
      response.status,
      err.message || `API ${response.status}`,
      err.errors || {},
    );
  }

  return { data: json.data, meta: json.meta || {} };
}

export function fetchSettings(locale?: string, options: { shell?: boolean } = {}) {
  const qs = options.shell ? "?shell=1" : "";
  return storefrontFetch<StoreSettings>(`/settings${qs}`, {}, locale);
}

export function fetchHomepage(locale?: string) {
  return storefrontFetch<{ sections: import("./types").HomepageSection[] }>(
    "/homepage",
    {},
    locale,
  );
}

export function fetchLocations(
  locale?: string,
  options: { sellingOnly?: boolean } = {},
) {
  const qs = options.sellingOnly ? "?selling_only=1" : "";
  return storefrontFetch<StoreLocation[]>(`/locations${qs}`, {}, locale);
}

export function fetchCategories(locale?: string) {
  return storefrontFetch<Category[]>("/categories", {}, locale);
}

export function fetchCategory(slug: string, locale?: string) {
  return storefrontFetch<Category>(`/categories/${encodeURIComponent(slug)}`, {}, locale);
}

export function fetchHomepageShelves(locale?: string) {
  return storefrontFetch<import("./types").HomepageCategoryShelf[]>(
    "/categories/homepage-shelves",
    {},
    locale,
  );
}

export function fetchBrands(locale?: string) {
  return storefrontFetch<Brand[]>("/brands", {}, locale);
}

export function fetchBrand(slug: string, locale?: string) {
  return storefrontFetch<Brand>(`/brands/${encodeURIComponent(slug)}`, {}, locale);
}

export function fetchProducts(
  params: Record<string, string | number | boolean> = {},
  locale?: string,
) {
  const qs = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (value !== "" && value !== undefined) {
      qs.set(key, String(value));
    }
  }
  const query = qs.toString();
  return storefrontFetch<ProductSummary[]>(`/products${query ? `?${query}` : ""}`, {}, locale);
}

export async function fetchProductsPage(
  params: Record<string, string | number | boolean> = {},
  locale?: string,
) {
  const qs = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (value !== "" && value !== undefined) {
      qs.set(key, String(value));
    }
  }
  const contentLocale = locale ?? activeContentLocale;
  const url = `${getApiBase()}${PREFIX}/products?${qs.toString()}`;
  const response = await fetch(url, {
    credentials: "include",
    headers: {
      Accept: "application/json",
      "X-Content-Locale": contentLocale,
    },
    signal: ssrReadTimeoutSignal(),
  });
  const json = (await response.json()) as ApiEnvelope<ProductSummary[]>;
  if (!response.ok || !json.success) {
    throw new ApiError(response.status, "Failed to load products");
  }
  return {
    data: json.data,
    meta: json.meta as unknown as ProductsMeta,
  };
}

export function fetchProduct(idOrSlug: string, locale?: string) {
  return storefrontFetch<ProductDetail>(`/products/${encodeURIComponent(idOrSlug)}`, {}, locale);
}

/** Custom Bundle builder meta (platforms, tabs, min/max). */
export function fetchCustomBundleMeta(locale?: string, platform?: string) {
  const qs = platform ? `?platform=${encodeURIComponent(platform)}` : "";
  return storefrontFetch<CustomBundleMeta>(`/custom-bundle/meta${qs}`, {}, locale);
}

/** Sell to us / trade-in form options. */
export function fetchSellToUsMeta(locale?: string) {
  return storefrontFetch<SellToUsMeta>(`/sell-to-us/meta`, {}, locale);
}

/** Verify an invoice belongs to the signed-in customer. */
export function verifySellToUsInvoice(token: string, invoiceNo: string) {
  return storefrontFetch<SellToUsVerifyResult>(`/sell-to-us/verify-invoice`, {
    method: "POST",
    headers: authHeaders(token),
    body: JSON.stringify({ invoice_no: invoiceNo }),
  });
}

/** Submit a trade-in request (multipart when photos are attached). */
export function submitSellToUsRequest(token: string, form: FormData) {
  return storefrontFetch<SellToUsRequestResult>(`/sell-to-us/requests`, {
    method: "POST",
    headers: authHeaders(token),
    body: form,
  });
}

/** Physical in-stock products for the Custom Bundle picker. */
export async function fetchCustomBundleProducts(
  params: {
    platform: string;
    tab?: string;
    q?: string;
    page?: number;
    per_page?: number;
  },
  locale?: string,
) {
  const qs = new URLSearchParams();
  qs.set("platform", params.platform);
  if (params.tab) qs.set("tab", params.tab);
  if (params.q) qs.set("q", params.q);
  if (params.page) qs.set("page", String(params.page));
  if (params.per_page) qs.set("per_page", String(params.per_page));
  const contentLocale = locale ?? activeContentLocale;
  const url = `${getApiBase()}${PREFIX}/custom-bundle/products?${qs.toString()}`;
  const response = await fetch(url, {
    credentials: "include",
    headers: {
      Accept: "application/json",
      "X-Content-Locale": contentLocale,
    },
  });
  const json = (await response.json()) as ApiEnvelope<ProductSummary[]>;
  if (!response.ok || !json.success) {
    throw new ApiError(
      response.status,
      (json as { message?: string }).message || "Failed to load bundle products",
    );
  }
  return {
    data: json.data,
    meta: json.meta as unknown as ProductsMeta & { min_items?: number; max_items?: number },
  };
}

export async function fetchProductReviews(
  idOrSlug: string,
  page = 1,
  perPage = 10,
  locale?: string,
) {
  const qs = `?page=${page}&per_page=${perPage}`;
  const json = await storefrontFetch<ProductReviewItem[]>(
    `/products/${encodeURIComponent(idOrSlug)}/reviews${qs}`,
    {},
    locale,
  );
  return {
    data: json.data,
    meta: json.meta as unknown as ProductsMeta,
  };
}

export function fetchReviewEligibility(idOrSlug: string, token: string, locale?: string) {
  return storefrontFetch<ReviewEligibility>(
    `/products/${encodeURIComponent(idOrSlug)}/reviews/eligibility`,
    {
      headers: { Authorization: `Bearer ${token}` },
    },
    locale,
  );
}

export function submitProductReview(
  idOrSlug: string,
  token: string,
  payload: { rating: number; title?: string; body: string },
  locale?: string,
) {
  return storefrontFetch<{ id: number; status: string; message: string }>(
    `/products/${encodeURIComponent(idOrSlug)}/reviews`,
    {
      method: "POST",
      headers: { Authorization: `Bearer ${token}` },
      body: JSON.stringify(payload),
    },
    locale,
  );
}

export function fetchAvailability(productId: number, variationId?: number, locale?: string) {
  const qs = variationId ? `?variation_id=${variationId}` : "";
  return storefrontFetch<ProductAvailability>(`/products/${productId}/availability${qs}`, {}, locale);
}

export function searchCatalog(
  q: string,
  limit = 8,
  type: import("./types").CatalogSearchType = "products",
  locale?: string,
) {
  const typeQs = type !== "products" ? `&type=${encodeURIComponent(type)}` : "";
  return storefrontFetch<SearchHit[]>(
    `/search?q=${encodeURIComponent(q)}&limit=${limit}${typeQs}`,
    {},
    locale,
  );
}

/** @deprecated Use searchCatalog — kept for callers that only search products. */
export function searchProducts(q: string, limit = 8, locale?: string) {
  return searchCatalog(q, limit, "products", locale);
}

export function validateCart(
  payload: {
    location_id?: number;
    coupon_code?: string;
    coupon_codes?: string[];
    items: CartApiItem[];
    shipping_rate_id?: string;
    destination?: {
      country?: string;
      state?: string;
      city?: string;
      zip_code?: string;
    };
  },
  token?: string,
) {
  const headers: Record<string, string> = {};
  if (token) {
    headers.Authorization = `Bearer ${token}`;
  }
  return storefrontFetch<CartValidation>("/cart/validate", {
    method: "POST",
    headers,
    body: JSON.stringify(payload),
  });
}

/** Inspect cart lines — returns per-line max quantity without failing on partial stock. */
export function inspectCart(
  payload: {
    location_id?: number;
    coupon_code?: string;
    coupon_codes?: string[];
    items: CartApiItem[];
    shipping_rate_id?: string;
    destination?: {
      country?: string;
      state?: string;
      city?: string;
      zip_code?: string;
    };
  },
  token?: string,
) {
  const headers: Record<string, string> = {};
  if (token) {
    headers.Authorization = `Bearer ${token}`;
  }
  return storefrontFetch<CartInspection>("/cart/validate", {
    method: "POST",
    headers,
    body: JSON.stringify({ ...payload, resolve: true }),
  });
}

export function validateCoupon(payload: {
  code: string;
  coupon_codes?: string[];
  location_id?: number;
  items: CartApiItem[];
}, token?: string) {
  const headers: Record<string, string> = {};
  if (token) {
    headers.Authorization = `Bearer ${token}`;
  }
  return storefrontFetch<CouponApplyResult>("/coupons/validate", {
    method: "POST",
    headers,
    body: JSON.stringify(payload),
  });
}

export function fetchAvailableCoupons(
  payload: {
    items: CartApiItem[];
    exclude_codes?: string[];
  },
  token?: string,
) {
  const headers: Record<string, string> = {};
  if (token) {
    headers.Authorization = `Bearer ${token}`;
  }
  return storefrontFetch<AvailableCouponsResult>("/coupons/available", {
    method: "POST",
    headers,
    body: JSON.stringify(payload),
  });
}

export function checkout(payload: Record<string, unknown>, token?: string) {
  const headers: Record<string, string> = {};
  if (token) {
    headers.Authorization = `Bearer ${token}`;
  }
  return storefrontFetch<CheckoutOrder>("/checkout", {
    method: "POST",
    headers,
    body: JSON.stringify(payload),
  });
}

export function fetchPaymentSession(
  provider: string,
  storefrontOrderId: string,
  locale: string,
  orderAccessToken: string,
) {
  return storefrontFetch<PaymentSession | { already_paid: boolean; order: CheckoutOrder }>(
    `/payments/${provider}/session`,
    {
      method: "POST",
      body: JSON.stringify({
        storefront_order_id: storefrontOrderId,
        order_access_token: orderAccessToken,
        locale,
      }),
    },
  );
}

export function confirmPaymentReturn(provider: string, payload: Record<string, unknown>) {
  return storefrontFetch<PaymentReturnResult>(`/payments/${provider}/return`, {
    method: "POST",
    body: JSON.stringify(payload),
  });
}

/** Authorization header helper for token-protected endpoints. */
function authHeaders(token: string): Record<string, string> {
  return { Authorization: `Bearer ${token}` };
}

export function registerCustomer(payload: {
  first_name: string;
  last_name?: string;
  email: string;
  mobile: string;
  password: string;
  password_confirmation: string;
  dial_code?: string;
  turnstile_token?: string;
}) {
  return storefrontFetch<AuthSession>("/auth/register", {
    method: "POST",
    body: JSON.stringify(payload),
  });
}

export function loginCustomer(payload: {
  login: string;
  password: string;
  turnstile_token?: string;
}) {
  const headers: Record<string, string> = {};
  if (typeof localStorage !== "undefined") {
    const guest = localStorage.getItem("gs-support-guest-v1");
    if (guest) {
      headers["X-Support-Guest-Token"] = guest;
    }
  }
  return storefrontFetch<AuthSession>("/auth/login", {
    method: "POST",
    headers,
    body: JSON.stringify(payload),
  });
}

export function logoutCustomer(token: string) {
  return storefrontFetch<{ message: string }>("/auth/logout", {
    method: "POST",
    headers: authHeaders(token),
  });
}

export function forgotPassword(email: string) {
  return storefrontFetch<{ message: string }>("/auth/forgot-password", {
    method: "POST",
    body: JSON.stringify({ email }),
  });
}

export function resetPassword(payload: {
  email: string;
  token: string;
  password: string;
  password_confirmation: string;
}) {
  return storefrontFetch<{ message: string }>("/auth/reset-password", {
    method: "POST",
    body: JSON.stringify(payload),
  });
}

export type SocialProvider = "google" | "facebook";

export function fetchSocialRedirectUrl(
  provider: SocialProvider,
  params: {
    intent?: "login" | "link";
    locale?: string;
    next?: string;
    token?: string | null;
  } = {},
) {
  const qs = new URLSearchParams({
    format: "json",
    intent: params.intent || "login",
  });
  if (params.locale) qs.set("locale", params.locale);
  if (params.next) qs.set("next", params.next);

  return storefrontFetch<{ url: string }>(
    `/auth/social/${provider}/redirect?${qs.toString()}`,
    {
      method: "GET",
      headers: params.token ? authHeaders(params.token) : undefined,
    },
  );
}

export function exchangeSocialCode(code: string) {
  return storefrontFetch<AuthSession>("/auth/social/exchange", {
    method: "POST",
    body: JSON.stringify({ code }),
  });
}

export function loginWithSocialToken(
  provider: SocialProvider,
  payload: {
    access_token?: string;
    id_token?: string;
    intent?: "login" | "link";
  },
  token?: string | null,
) {
  return storefrontFetch<AuthSession>(`/auth/social/${provider}/token`, {
    method: "POST",
    headers: token ? authHeaders(token) : undefined,
    body: JSON.stringify(payload),
  });
}

export function fetchSocialIdentities(token: string) {
  return storefrontFetch<{
    identities: Array<{ provider: string; email: string | null; connected: boolean }>;
  }>("/account/social", {
    headers: authHeaders(token),
  });
}

export function disconnectSocialProvider(token: string, provider: SocialProvider) {
  return storefrontFetch<{
    message: string;
    identities: Array<{ provider: string; email: string | null; connected: boolean }>;
  }>(`/account/social/${provider}`, {
    method: "DELETE",
    headers: authHeaders(token),
  });
}

export function verifyEmail(
  payload: { code: string; email?: string },
  token?: string | null,
) {
  return storefrontFetch<{ message: string; contact: AuthContact }>(
    "/auth/email/verify",
    {
      method: "POST",
      headers: token ? authHeaders(token) : undefined,
      body: JSON.stringify(payload),
    },
  );
}

export function resendEmailVerification(
  payload: { email?: string } = {},
  token?: string | null,
) {
  return storefrontFetch<{ message: string }>("/auth/email/resend", {
    method: "POST",
    headers: token ? authHeaders(token) : undefined,
    body: JSON.stringify(payload),
  });
}

export function fetchProfile(token: string) {
  return storefrontFetch<AuthContact>("/account/profile", {
    headers: authHeaders(token),
  });
}

export function updateProfile(
  token: string,
  payload: { first_name?: string; last_name?: string; email?: string; mobile?: string },
) {
  return storefrontFetch<AuthContact>("/account/profile", {
    method: "PUT",
    headers: authHeaders(token),
    body: JSON.stringify(payload),
  });
}

export function uploadProfileAvatar(token: string, file: File) {
  const body = new FormData();
  body.append("avatar", file);
  return storefrontFetch<AuthContact>("/account/profile/avatar", {
    method: "POST",
    headers: authHeaders(token),
    body,
  });
}

export function deleteProfileAvatar(token: string) {
  return storefrontFetch<AuthContact>("/account/profile/avatar", {
    method: "DELETE",
    headers: authHeaders(token),
  });
}

export function changePassword(
  token: string,
  payload: {
    current_password: string;
    password: string;
    password_confirmation: string;
  },
) {
  return storefrontFetch<AuthSession>("/account/password", {
    method: "PUT",
    headers: authHeaders(token),
    body: JSON.stringify(payload),
  });
}

/** Soft delete request — staff processes offline; does not hard-delete the contact. */
export function requestAccountDeletion(token: string) {
  return storefrontFetch<{ message: string; contact: AuthContact }>("/account/delete-request", {
    method: "POST",
    headers: authHeaders(token),
  });
}

export function updateAddress(
  token: string,
  payload: {
    address_line_1?: string;
    address_line_2?: string;
    city?: string;
    state?: string;
    country?: string;
    zip_code?: string;
  },
) {
  return storefrontFetch<AuthContact>("/account/address", {
    method: "PUT",
    headers: authHeaders(token),
    body: JSON.stringify(payload),
  });
}

export function fetchOrders(
  token: string,
  opts: { page?: number; perPage?: number; paymentStatus?: string } = {},
) {
  const qs = new URLSearchParams();
  if (opts.page) qs.set("page", String(opts.page));
  if (opts.perPage) qs.set("per_page", String(opts.perPage));
  if (opts.paymentStatus) qs.set("payment_status", opts.paymentStatus);
  const suffix = qs.toString() ? `?${qs.toString()}` : "";
  return storefrontFetch<AccountOrder[]>(`/account/orders${suffix}`, {
    headers: authHeaders(token),
  });
}

export function fetchOrder(token: string, orderId: number) {
  return storefrontFetch<AccountOrderDetail>(`/account/orders/${orderId}`, {
    headers: authHeaders(token),
  });
}

/** Fresh order access token for paying an unpaid order (rotates any older guest token). */
export function fetchOrderPaymentAccess(token: string, orderId: number) {
  return storefrontFetch<{ storefront_order_id: string; order_access_token: string }>(
    `/account/orders/${orderId}/payment-access`,
    {
      method: "POST",
      headers: authHeaders(token),
    },
  );
}

export function fetchOrderInvoiceUrl(token: string, orderId: number) {
  return storefrontFetch<{ invoice_print_url: string }>(`/account/orders/${orderId}/invoice`, {
    headers: authHeaders(token),
  });
}

export function fetchRewardPoints(token: string) {
  return storefrontFetch<RewardPointsBalance>("/account/reward-points", {
    headers: authHeaders(token),
  });
}

export function fetchAccountCoupons(token: string) {
  return storefrontFetch<SavedCoupon[]>("/account/coupons", {
    headers: authHeaders(token),
  });
}

export function saveAccountCoupon(token: string, code: string) {
  return storefrontFetch<SavedCoupon>("/account/coupons", {
    method: "POST",
    headers: authHeaders(token),
    body: JSON.stringify({ code }),
  });
}

export function fetchUsedAccountCoupons(token: string) {
  return storefrontFetch<UsedCoupon[]>("/account/coupons/used", {
    headers: authHeaders(token),
  });
}

export function validateRewardPoints(
  token: string,
  payload: { requested_points: number; order_total: number },
) {
  return storefrontFetch<RewardPointsValidation>("/account/reward-points/validate", {
    method: "POST",
    headers: authHeaders(token),
    body: JSON.stringify(payload),
  });
}

/** Health-check (connectivity / CORS). */
export function pingApi() {
  return storefrontFetch<{
    status: string;
    service: string;
    version: string;
    time: string;
  }>("/ping");
}

export interface ContactFormPayload {
  name: string;
  email: string;
  phone: string;
  message: string;
  turnstile_token?: string;
}

export function submitContactForm(payload: ContactFormPayload) {
  return storefrontFetch<{ message: string }>("/contact", {
    method: "POST",
    body: JSON.stringify(payload),
  });
}

/** Guest order lookup by invoice + phone or email. */
export function trackOrderLookup(
  payload: { invoice_no: string; phone?: string; email?: string },
  locale?: string,
) {
  return storefrontFetch<import("./types").TrackedOrder>(
    "/track-order",
    { method: "POST", body: JSON.stringify(payload) },
    locale,
  );
}

/** Community CMS list (tournaments / events / news). */
export function fetchCommunityPosts(
  params: {
    type?: import("./types").CommunityPostType;
    scope?: "upcoming" | "previous";
    q?: string;
  } = {},
  locale?: string,
) {
  const qs = new URLSearchParams();
  if (params.type) qs.set("type", params.type);
  if (params.scope) qs.set("scope", params.scope);
  if (params.q) qs.set("q", params.q);
  const suffix = qs.toString() ? `?${qs}` : "";
  return storefrontFetch<import("./types").CommunityPostSummary[]>(
    `/community/posts${suffix}`,
    {},
    locale,
  );
}

export function fetchCommunityPost(slug: string, locale?: string) {
  return storefrontFetch<import("./types").CommunityPostDetail>(
    `/community/posts/${encodeURIComponent(slug)}`,
    {},
    locale,
  );
}

/** Internal registration (name + mobile) for tournament/event posts. */
export function submitCommunityApplication(
  slug: string,
  payload: {
    name: string;
    mobile: string;
    dial_code?: string;
    source?: "web" | "mobile";
    turnstile_token?: string;
  },
  locale?: string,
) {
  return storefrontFetch<{
    id: number;
    status: string;
    name: string;
    mobile: string;
    post_slug: string;
    post_type: string;
  }>(
    `/community/posts/${encodeURIComponent(slug)}/applications`,
    { method: "POST", body: JSON.stringify(payload) },
    locale,
  );
}

export function fetchRequestProductMeta(locale?: string) {
  return storefrontFetch<import("./types").RequestProductMeta>(
    "/request-product/meta",
    {},
    locale,
  );
}

export function submitRequestProduct(
  payload: {
    name: string;
    email: string;
    phone?: string;
    dial_code?: string;
    product_name: string;
    platform?: string;
    notes?: string;
    turnstile_token?: string;
  },
  token?: string | null,
) {
  return storefrontFetch<{ id: number; status: string; product_name: string }>(
    "/request-product/requests",
    {
      method: "POST",
      headers: token ? authHeaders(token) : undefined,
      body: JSON.stringify(payload),
    },
  );
}

export type RepairStatusSearchType = "job_sheet_no" | "invoice_no" | "mobile_num";

export type RepairStatusActivity = {
  date: string | null;
  date_label: string | null;
  action: string;
  by: string;
  note: string | null;
};

export type RepairStatusItem = {
  job_sheet_no: string;
  brand: string | null;
  device: string | null;
  model: string | null;
  serial_no: string | null;
  status: string | null;
  status_color: string | null;
  due_date: string | null;
  due_date_label: string | null;
  activities: RepairStatusActivity[];
};

export type RepairStatusLookupPayload = {
  search_type: RepairStatusSearchType;
  search_number: string;
  serial_no?: string;
  turnstile_token?: string;
};

export function lookupRepairStatus(payload: RepairStatusLookupPayload, locale?: string) {
  return storefrontFetch<{ repairs: RepairStatusItem[] }>(
    "/repair/status",
    {
      method: "POST",
      body: JSON.stringify(payload),
    },
    locale,
  );
}

/** Authenticated: repairs for the signed-in contact (phone + contact id). */
export function fetchAccountRepairs(token: string, locale?: string) {
  return storefrontFetch<{ repairs: RepairStatusItem[] }>(
    "/account/repairs",
    {
      headers: authHeaders(token),
    },
    locale,
  );
}

export type DeviceTrackService = {
  id: number | null;
  tracking_code: string;
  status: string;
  status_display: string;
  device_serial_number: string;
  notes: string | null;
  submitted_at: string | null;
  status_updated_at: string | null;
  client_name: string;
  phone: string;
  device_model: {
    id: number | null;
    name: string;
    brand: string;
    full_name: string;
  } | null;
  store_profile: {
    id: number | null;
    name: string;
  } | null;
};

export type DeviceTrackPayload = {
  phone_number?: string;
  phone?: string;
  turnstile_token?: string;
};

/** Public: console/device services by phone (Accounts Device Track proxy). */
export function lookupDeviceTrack(payload: DeviceTrackPayload, locale?: string) {
  return storefrontFetch<{ count: number; services: DeviceTrackService[] }>(
    "/device/track",
    {
      method: "POST",
      body: JSON.stringify(payload),
    },
    locale,
  );
}

/** Authenticated: services for the signed-in contact mobile. */
export function fetchAccountDeviceServices(token: string, locale?: string) {
  return storefrontFetch<{ count: number; services: DeviceTrackService[] }>(
    "/account/device-services",
    {
      headers: authHeaders(token),
    },
    locale,
  );
}

export function subscribeNewsletter(payload: { email: string; turnstile_token?: string }) {
  return storefrontFetch<{ status: string; message: string }>("/newsletter/subscribe", {
    method: "POST",
    body: JSON.stringify(payload),
  });
}

export function fetchPhoneCountries() {
  return storefrontFetch<import("./phone-validation").PhoneCountry[]>("/phone-countries");
}

export function fetchGeoCountries() {
  return storefrontFetch<import("./phone-validation").GeoCountry[]>("/geo/countries");
}

export function fetchGeoStates(countryCode: string) {
  return storefrontFetch<import("./phone-validation").GeoState[]>(
    `/geo/states/${encodeURIComponent(countryCode)}`,
  );
}

export type BostaDistrict = {
  id: string;
  label: string;
  zone: string | null;
};

export type BostaDistrictsResponse = {
  city_code: string | null;
  city_name: string | null;
  districts: BostaDistrict[];
};

/** Bosta districts for a governorate when courier is enabled. */
export function fetchBostaDistricts(stateCode: string, locale?: string) {
  const qs = new URLSearchParams({ state: stateCode });
  return storefrontFetch<BostaDistrictsResponse>(
    `/geo/bosta-districts?${qs.toString()}`,
    {},
    locale,
  );
}

export type AddCustomerPayload = {
  first_name: string;
  last_name: string;
  email: string;
  birth_date: string;
  country: string;
  state: string;
  mobile: string;
  dial_code?: string;
  turnstile_token?: string;
};

export type AddCustomerResult = {
  contact: {
    id: number;
    name: string;
    first_name: string | null;
    last_name: string | null;
    email: string | null;
    mobile: string;
    country: string | null;
    state: string | null;
    dob: string | null;
  };
  message: string;
  created: boolean;
};

export function addCustomer(payload: AddCustomerPayload) {
  return storefrontFetch<AddCustomerResult>("/customers/add", {
    method: "POST",
    body: JSON.stringify(payload),
  });
}

export function fetchWishlist(token: string, locale?: string) {
  return storefrontFetch<WishlistPayload>("/wishlist", { headers: authHeaders(token) }, locale);
}

export function addToWishlist(token: string, productId: number, locale?: string) {
  return storefrontFetch<WishlistPayload>(
    "/wishlist",
    {
      method: "POST",
      headers: authHeaders(token),
      body: JSON.stringify({ product_id: productId }),
    },
    locale,
  );
}

export function removeFromWishlist(token: string, productId: number, locale?: string) {
  return storefrontFetch<WishlistPayload>(
    `/wishlist/${productId}`,
    {
      method: "DELETE",
      headers: authHeaders(token),
    },
    locale,
  );
}

export function mergeWishlist(token: string, productIds: number[], locale?: string) {
  return storefrontFetch<WishlistPayload>(
    "/wishlist/merge",
    {
      method: "POST",
      headers: authHeaders(token),
      body: JSON.stringify({ product_ids: productIds }),
    },
    locale,
  );
}

/** Digital games listing by platform (`4` PS4, `5` PS5, `xbox`). */
export function fetchDigitalGames(
  platform: "4" | "5" | "xbox",
  page = 1,
  locale?: string,
  q?: string,
  productType: "game" | "subscription" = "game",
  inStockOnly = false,
) {
  const params = new URLSearchParams({
    platform,
    page: String(page),
    product_type: productType === "subscription" ? "subscription" : "game",
  });
  const term = q?.trim();
  if (term) {
    params.set("q", term);
  }
  if (inStockOnly) {
    params.set("in_stock_only", "1");
  }
  return storefrontFetch<{
    platform: string;
    product_type?: string;
    skus: import("./types").DigitalSkus;
    games: import("./types").DigitalGameSummary[];
    meta: { current_page: number; last_page: number; per_page: number; total: number | null };
    debug?: Record<string, unknown>;
  }>(`/digital/games?${params.toString()}`, {}, locale);
}

export function fetchDigitalGame(id: number, locale?: string) {
  return storefrontFetch<{
    game: Record<string, unknown>;
    skus: import("./types").DigitalSkus;
  }>(`/digital/games/${id}`, {}, locale);
}

export function fetchDigitalCardCategories(locale?: string) {
  return storefrontFetch<{
    categories: import("./types").DigitalCardCategory[];
    skus: import("./types").DigitalSkus;
  }>("/digital/card-categories", {}, locale);
}

export function checkDigitalGameStock(
  payload: {
    game_id: number;
    type: "primary" | "secondary" | "full" | "signin" | "home";
    platform: "4" | "5" | "xbox";
  },
  locale?: string,
) {
  return storefrontFetch<Record<string, unknown>>(
    "/digital/check-stock",
    { method: "POST", body: JSON.stringify(payload) },
    locale,
  );
}

export function submitDigitalReview(
  payload: {
    stars: number;
    comment?: string;
    game_id?: number;
    card_category_id?: number;
  },
  token: string,
  locale?: string,
) {
  return storefrontFetch<Record<string, unknown>>(
    "/digital/reviews",
    {
      method: "POST",
      headers: { Authorization: `Bearer ${token}` },
      body: JSON.stringify(payload),
    },
    locale,
  );
}

export function checkDigitalCardStock(cardCategoryId: number, locale?: string) {
  return storefrontFetch<Record<string, unknown>>(
    "/digital/check-card-stock",
    {
      method: "POST",
      body: JSON.stringify({ card_category_id: cardCategoryId }),
    },
    locale,
  );
}

export type { AvailabilityLocation, ProductAvailability, ProductDetail, ProductSummary, StoreSettings };

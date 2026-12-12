import { File, Paths } from "expo-file-system";
import { API_BASE, CLIENT_HEADER } from "./config";
import type {
  AccountOrder,
  AccountOrderDetail,
  ApiEnvelope,
  ApiErrorBody,
  AuthContact,
  AuthSession,
  Brand,
  CartApiItem,
  Category,
  CheckoutOrder,
  ContentLocale,
  HomepageSection,
  PaymentSession,
  ProductAvailability,
  ProductDetail,
  ProductReviewItem,
  ProductSummary,
  ReviewEligibility,
  StoreLocation,
  StoreSettings,
  WishlistPayload,
} from "./types";

const PREFIX = "/api/storefront/v1";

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

type FetchResult<T> = { data: T; meta: Record<string, unknown> };
export type { FetchResult };

let activeContentLocale: ContentLocale = "en";
let onUnauthorized: (() => void) | null = null;

export function setActiveContentLocale(locale: ContentLocale): void {
  activeContentLocale = locale;
}

export function getActiveContentLocale(): ContentLocale {
  return activeContentLocale;
}

export function setUnauthorizedHandler(handler: (() => void) | null): void {
  onUnauthorized = handler;
}

export function authHeaders(token: string | null | undefined): Record<string, string> {
  return token ? { Authorization: `Bearer ${token}` } : {};
}

export async function storefrontFetch<T>(
  path: string,
  options: RequestInit & { timeoutMs?: number } = {},
  locale?: ContentLocale,
): Promise<FetchResult<T>> {
  const url = `${API_BASE}${PREFIX}${path}`;
  const contentLocale = locale ?? activeContentLocale;
  const { timeoutMs = 30000, ...fetchOptions } = options;
  const headers: Record<string, string> = {
    Accept: "application/json",
    "X-Content-Locale": contentLocale,
    "X-Storefront-Client": CLIENT_HEADER,
    ...(fetchOptions.headers as Record<string, string> | undefined),
  };

  if (
    fetchOptions.body &&
    !(fetchOptions.body instanceof FormData) &&
    !headers["Content-Type"]
  ) {
    headers["Content-Type"] = "application/json";
  }

  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeoutMs);
  let response: Response;
  try {
    response = await fetch(url, {
      ...fetchOptions,
      headers,
      signal: fetchOptions.signal ?? controller.signal,
    });
  } catch (e) {
    clearTimeout(timer);
    if (e instanceof Error && e.name === "AbortError") {
      throw new ApiError(408, "Request timed out");
    }
    throw e;
  } finally {
    clearTimeout(timer);
  }

  let json: ApiEnvelope<T> | ApiErrorBody;
  try {
    json = (await response.json()) as ApiEnvelope<T> | ApiErrorBody;
  } catch {
    throw new ApiError(
      response.status,
      response.ok ? "Invalid JSON response" : `API ${response.status}`,
    );
  }

  if (!response.ok || !json.success) {
    const err = json as ApiErrorBody;
    const authHeader = headers.Authorization || headers.authorization;
    const isPublicAuthAttempt =
      path === "/auth/login" ||
      path === "/auth/register" ||
      path.startsWith("/auth/forgot-password") ||
      path.startsWith("/auth/reset-password") ||
      path.startsWith("/auth/social/");
    if (response.status === 401 && authHeader && !isPublicAuthAttempt) {
      onUnauthorized?.();
    }
    throw new ApiError(
      response.status,
      err.message || `API ${response.status}`,
      err.errors || {},
    );
  }

  return { data: json.data, meta: (json.meta as Record<string, unknown>) || {} };
}

export function fetchSettings(locale?: ContentLocale) {
  return storefrontFetch<StoreSettings>("/settings", {}, locale);
}

export function fetchHomepage(locale?: ContentLocale) {
  return storefrontFetch<{ sections: HomepageSection[] }>("/homepage", {}, locale);
}

export function fetchHomepageShelves(locale?: ContentLocale) {
  return storefrontFetch<import("./types").HomepageCategoryShelf[]>(
    "/categories/homepage-shelves",
    {},
    locale,
  );
}

export function fetchProducts(
  query: Record<string, string | number | boolean | undefined> = {},
  locale?: ContentLocale,
) {
  const params = new URLSearchParams();
  Object.entries(query).forEach(([key, value]) => {
    if (value !== undefined && value !== "") {
      params.set(key, String(value));
    }
  });
  const qs = params.toString();
  return storefrontFetch<ProductSummary[]>(
    `/products${qs ? `?${qs}` : ""}`,
    {},
    locale,
  );
}

export function fetchProduct(idOrSlug: string, locale?: ContentLocale) {
  return storefrontFetch<ProductDetail>(
    `/products/${encodeURIComponent(idOrSlug)}`,
    {},
    locale,
  );
}

export function fetchCategories(locale?: ContentLocale) {
  return storefrontFetch<Category[]>("/categories", {}, locale);
}

export function fetchCategory(slug: string, locale?: ContentLocale) {
  return storefrontFetch<Category>(
    `/categories/${encodeURIComponent(slug)}`,
    {},
    locale,
  );
}

export function fetchBrands(locale?: ContentLocale) {
  return storefrontFetch<Brand[]>("/brands", {}, locale);
}

export function fetchBrand(slug: string, locale?: ContentLocale) {
  return storefrontFetch<Brand>(`/brands/${encodeURIComponent(slug)}`, {}, locale);
}

export function searchCatalog(
  q: string,
  opts: {
    limit?: number;
    type?: import("./types").CatalogSearchType;
  } = {},
  locale?: ContentLocale,
) {
  const limit = opts.limit ?? 20;
  const type = opts.type ?? "products";
  const typeQs = type !== "products" ? `&type=${encodeURIComponent(type)}` : "";
  return storefrontFetch<import("./types").SearchHit[]>(
    `/search?q=${encodeURIComponent(q)}&limit=${limit}${typeQs}`,
    {},
    locale,
  );
}

/** @deprecated Prefer searchCatalog — product-only autocomplete. */
export function searchProducts(q: string, locale?: ContentLocale) {
  return searchCatalog(q, { type: "products" }, locale);
}

export function fetchLocations(sellingOnly = false, locale?: ContentLocale) {
  const qs = sellingOnly ? "?selling_only=1" : "";
  return storefrontFetch<StoreLocation[]>(`/locations${qs}`, {}, locale);
}

export async function login(loginId: string, password: string, turnstileToken?: string) {
  let headers: Record<string, string> = {};
  try {
    const { guestTokenHeader } = await import("./support-chat");
    headers = await guestTokenHeader();
  } catch {
    // optional
  }
  return storefrontFetch<AuthSession>("/auth/login", {
    method: "POST",
    headers,
    body: JSON.stringify({
      login: loginId,
      password,
      ...(turnstileToken ? { turnstile_token: turnstileToken } : {}),
    }),
  });
}

export type SocialProvider = "google" | "facebook";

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

export function register(body: Record<string, unknown>) {
  return storefrontFetch<AuthSession>("/auth/register", {
    method: "POST",
    body: JSON.stringify(body),
  });
}

export function logout(token: string) {
  return storefrontFetch("/auth/logout", {
    method: "POST",
    headers: authHeaders(token),
  });
}

export function fetchProfile(token: string) {
  return storefrontFetch<AuthContact>("/account/profile", {
    headers: authHeaders(token),
  });
}

export function fetchOrders(
  token: string,
  opts: { page?: number; perPage?: number; paymentStatus?: string } = {},
) {
  const page = opts.page ?? 1;
  const perPage = opts.perPage ?? 20;
  const qs = new URLSearchParams({
    page: String(page),
    per_page: String(perPage),
  });
  if (opts.paymentStatus) {
    qs.set("payment_status", opts.paymentStatus);
  }
  return storefrontFetch<AccountOrder[]>(`/account/orders?${qs.toString()}`, {
    headers: authHeaders(token),
  });
}

export function fetchPhoneCountries() {
  return storefrontFetch<import("./types").PhoneCountry[]>("/phone-countries");
}

export function fetchOrder(token: string, orderId: number) {
  return storefrontFetch<AccountOrderDetail>(`/account/orders/${orderId}`, {
    headers: authHeaders(token),
  });
}

/** Fresh order access token for paying an unpaid order (`POST /payments/{provider}/session`). */
export function fetchOrderPaymentAccess(token: string, orderId: number) {
  return storefrontFetch<{ storefront_order_id: string; order_access_token: string }>(
    `/account/orders/${orderId}/payment-access`,
    { method: "POST", headers: authHeaders(token) },
  );
}

export function fetchOrderInvoiceUrl(token: string, orderId: number) {
  return storefrontFetch<{ invoice_print_url: string }>(
    `/account/orders/${orderId}/invoice`,
    { headers: authHeaders(token) },
  );
}

export function validateCart(
  items: CartApiItem[],
  extras: Record<string, unknown> = {},
  token?: string | null,
) {
  return storefrontFetch<import("./types").CartValidationResult>("/cart/validate", {
    method: "POST",
    headers: authHeaders(token),
    body: JSON.stringify({ items, resolve: true, ...extras }),
  });
}

export function checkout(
  body: Record<string, unknown>,
  token?: string | null,
) {
  return storefrontFetch<CheckoutOrder>("/checkout", {
    method: "POST",
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
}

export function fetchPaymentSession(
  provider: string,
  storefrontOrderId: string,
  locale?: ContentLocale,
  token?: string | null,
  orderAccessToken?: string | null,
) {
  return storefrontFetch<PaymentSession | { already_paid: boolean }>(`/payments/${provider}/session`, {
    method: "POST",
    headers: authHeaders(token),
    body: JSON.stringify({
      storefront_order_id: storefrontOrderId,
      order_access_token: orderAccessToken ?? "",
      locale: locale ?? activeContentLocale,
    }),
  });
}

export function confirmPaymentReturn(
  provider: string,
  body: Record<string, unknown>,
  token?: string | null,
) {
  return storefrontFetch(`/payments/${provider}/return`, {
    method: "POST",
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
}

export function fetchWishlist(token: string) {
  return storefrontFetch<WishlistPayload>("/wishlist", {
    headers: authHeaders(token),
  });
}

export function addWishlist(token: string, productId: number) {
  return storefrontFetch<WishlistPayload>("/wishlist", {
    method: "POST",
    headers: authHeaders(token),
    body: JSON.stringify({ product_id: productId }),
  });
}

export function removeWishlist(token: string, productId: number) {
  return storefrontFetch<WishlistPayload>(`/wishlist/${productId}`, {
    method: "DELETE",
    headers: authHeaders(token),
  });
}

export function mergeWishlist(token: string, productIds: number[]) {
  return storefrontFetch<WishlistPayload>("/wishlist/merge", {
    method: "POST",
    headers: authHeaders(token),
    body: JSON.stringify({ product_ids: productIds }),
  });
}

export function fetchRewardPoints(token: string) {
  return storefrontFetch<import("./types").RewardPointsBalance>("/account/reward-points", {
    headers: authHeaders(token),
  });
}

export function fetchAccountCoupons(token: string) {
  return storefrontFetch<import("./types").SavedCoupon[]>("/account/coupons", {
    headers: authHeaders(token),
  });
}

export function saveAccountCoupon(token: string, code: string) {
  return storefrontFetch<import("./types").SavedCoupon>("/account/coupons", {
    method: "POST",
    headers: authHeaders(token),
    body: JSON.stringify({ code }),
  });
}

export function fetchUsedAccountCoupons(token: string) {
  return storefrontFetch<import("./types").UsedCoupon[]>("/account/coupons/used", {
    headers: authHeaders(token),
  });
}

export function fetchGeoCountries() {
  return storefrontFetch<import("./types").GeoCountry[]>("/geo/countries");
}

export function fetchGeoStates(countryCode: string) {
  return storefrontFetch<import("./types").GeoState[]>(
    `/geo/states/${encodeURIComponent(countryCode)}`,
  );
}

export function fetchBostaDistricts(stateCode: string, locale?: ContentLocale) {
  const qs = new URLSearchParams({ state: stateCode });
  return storefrontFetch<import("./types").BostaDistrictsResponse>(
    `/geo/bosta-districts?${qs.toString()}`,
    {},
    locale,
  );
}

export function validateCoupons(
  body: Record<string, unknown>,
  token: string,
) {
  return storefrontFetch("/coupons/validate", {
    method: "POST",
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
}

export function availableCoupons(
  body: {
    items: Array<{ variation_id: number; quantity: number }>;
    exclude_codes?: string[];
  },
  token: string,
) {
  return storefrontFetch<import("./types").AvailableCouponsResult>(
    "/coupons/available",
    {
      method: "POST",
      headers: authHeaders(token),
      body: JSON.stringify(body),
    },
  );
}

export function validateRewardPoints(
  token: string,
  payload: { requested_points: number; order_total: number },
) {
  return storefrontFetch<import("./types").RewardPointsValidation>(
    "/account/reward-points/validate",
    {
      method: "POST",
      headers: authHeaders(token),
      body: JSON.stringify(payload),
    },
  );
}

export function fetchDigitalGames(
  platform: "4" | "5" | "xbox" = "4",
  page = 1,
  locale?: ContentLocale,
  q?: string,
  productType: "game" | "subscription" = "game",
  inStockOnly = false,
) {
  const qs = new URLSearchParams({
    platform,
    page: String(page),
    product_type: productType === "subscription" ? "subscription" : "game",
  });
  const term = (q || "").trim();
  if (term) {
    qs.set("q", term);
  }
  if (inStockOnly) {
    qs.set("in_stock_only", "1");
  }
  return storefrontFetch<{
    platform: string;
    product_type?: string;
    skus: import("./types").DigitalSkus;
    games: import("./types").DigitalGameSummary[];
    meta: { current_page: number; last_page: number; per_page: number; total: number | null };
  }>(`/digital/games?${qs.toString()}`, {}, locale);
}

export function fetchDigitalGame(id: number, locale?: ContentLocale) {
  return storefrontFetch<{
    game: Record<string, unknown>;
    skus: import("./types").DigitalSkus;
  }>(`/digital/games/${id}`, {}, locale);
}

export function fetchCardCategories(locale?: ContentLocale) {
  return storefrontFetch<{
    categories: Array<
      Partial<import("./types").DigitalCardCategory> & { id: number; title?: string }
    >;
    skus: import("./types").DigitalSkus;
  }>("/digital/card-categories", {}, locale);
}

export function submitContact(body: Record<string, unknown>) {
  return storefrontFetch("/contact", {
    method: "POST",
    body: JSON.stringify(body),
  });
}

export function subscribeNewsletter(
  payload: { email: string; turnstile_token?: string },
  locale?: ContentLocale,
) {
  return storefrontFetch<{ status: string; message: string }>(
    "/newsletter/subscribe",
    { method: "POST", body: JSON.stringify(payload) },
    locale,
  );
}

export function repairStatus(body: Record<string, unknown>) {
  return storefrontFetch("/repair/status", {
    method: "POST",
    body: JSON.stringify(body),
  });
}

export function fetchAccountRepairs(token: string) {
  return storefrontFetch<{
    repairs?: Array<Record<string, unknown>>;
  }>("/account/repairs", {
    headers: authHeaders(token),
  });
}

export function trackDevice(body: {
  phone_number?: string;
  phone?: string;
  turnstile_token?: string;
}) {
  return storefrontFetch<{
    count?: number;
    services?: Array<Record<string, unknown>>;
  }>("/device/track", {
    method: "POST",
    body: JSON.stringify(body),
  });
}

export function fetchAccountDeviceServices(token: string) {
  return storefrontFetch<{
    count?: number;
    services?: Array<Record<string, unknown>>;
  }>("/account/device-services", {
    headers: authHeaders(token),
  });
}

export function registerDevice(
  token: string,
  payload: { platform: "ios" | "android"; token: string; locale?: string },
) {
  return storefrontFetch("/account/devices", {
    method: "POST",
    headers: authHeaders(token),
    body: JSON.stringify(payload),
  });
}

export function unregisterDevice(authToken: string, pushToken: string) {
  return storefrontFetch(
    `/account/devices/${encodeURIComponent(pushToken)}`,
    {
      method: "DELETE",
      headers: authHeaders(authToken),
    },
  );
}

export function updateProfile(
  token: string,
  payload: Record<string, unknown>,
) {
  return storefrontFetch<AuthContact>("/account/profile", {
    method: "PUT",
    headers: authHeaders(token),
    body: JSON.stringify(payload),
  });
}

export async function uploadProfileAvatar(
  token: string,
  uri: string,
  fileName = "avatar.jpg",
) {
  // Expo fetch only accepts Blob/File parts — RN `{ uri, name, type }` throws
  // "Unsupported FormDataPart implementation".
  const source = new File(uri);
  const lower = fileName.toLowerCase();
  const safeName = lower.endsWith(".png")
    ? "avatar.png"
    : lower.endsWith(".webp")
      ? "avatar.webp"
      : "avatar.jpg";
  const upload = new File(Paths.cache, safeName);
  if (upload.exists) {
    upload.delete();
  }
  await source.copy(upload);

  const body = new FormData();
  body.append("avatar", upload);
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

export function updateAddress(
  token: string,
  payload: Record<string, unknown>,
) {
  return storefrontFetch<AuthContact>("/account/address", {
    method: "PUT",
    headers: authHeaders(token),
    body: JSON.stringify(payload),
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
      headers: authHeaders(token),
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
    headers: authHeaders(token),
    body: JSON.stringify(payload),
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

export function requestAccountDeletion(token: string) {
  return storefrontFetch<{ message: string; contact: AuthContact }>(
    "/account/delete-request",
    {
      method: "POST",
      headers: authHeaders(token),
    },
  );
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

export function fetchProductReviews(
  idOrSlug: string,
  page = 1,
  perPage = 10,
  locale?: ContentLocale,
) {
  const qs = `?page=${page}&per_page=${perPage}`;
  return storefrontFetch<ProductReviewItem[]>(
    `/products/${encodeURIComponent(idOrSlug)}/reviews${qs}`,
    {},
    locale,
  );
}

export function fetchReviewEligibility(
  idOrSlug: string,
  token: string,
  locale?: ContentLocale,
) {
  return storefrontFetch<ReviewEligibility>(
    `/products/${encodeURIComponent(idOrSlug)}/reviews/eligibility`,
    { headers: authHeaders(token) },
    locale,
  );
}

export function submitProductReview(
  idOrSlug: string,
  token: string,
  payload: { rating: number; title?: string; body: string },
  locale?: ContentLocale,
) {
  return storefrontFetch<{ id: number; status: string; message: string }>(
    `/products/${encodeURIComponent(idOrSlug)}/reviews`,
    {
      method: "POST",
      headers: authHeaders(token),
      body: JSON.stringify(payload),
    },
    locale,
  );
}

export function fetchAvailability(
  productId: number,
  variationId?: number,
  locale?: ContentLocale,
) {
  const qs = variationId != null ? `?variation_id=${variationId}` : "";
  return storefrontFetch<ProductAvailability>(
    `/products/${productId}/availability${qs}`,
    {},
    locale,
  );
}

export function checkDigitalGameStock(
  payload: {
    game_id: number;
    type: "primary" | "secondary" | "full" | "signin" | "home";
    platform: "4" | "5" | "xbox";
  },
  locale?: ContentLocale,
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
  locale?: ContentLocale,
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

export function checkDigitalCardStock(
  cardCategoryId: number,
  locale?: ContentLocale,
) {
  return storefrontFetch<Record<string, unknown>>(
    "/digital/check-card-stock",
    {
      method: "POST",
      body: JSON.stringify({ card_category_id: cardCategoryId }),
    },
    locale,
  );
}

/** Guest order lookup by invoice + phone or email. */
export function trackOrderLookup(
  payload: { invoice_no: string; phone?: string; email?: string },
  locale?: ContentLocale,
) {
  return storefrontFetch<import("./types").TrackedOrder>(
    "/track-order",
    { method: "POST", body: JSON.stringify(payload) },
    locale,
  );
}

export function fetchCommunityPosts(
  params: {
    type?: import("./types").CommunityPostType;
    scope?: "upcoming" | "previous";
    q?: string;
    limit?: number;
  } = {},
  locale?: ContentLocale,
) {
  const qs = new URLSearchParams();
  if (params.type) qs.set("type", params.type);
  if (params.scope) qs.set("scope", params.scope);
  if (params.q?.trim()) qs.set("q", params.q.trim());
  if (params.limit) qs.set("limit", String(params.limit));
  const suffix = qs.toString() ? `?${qs}` : "";
  return storefrontFetch<import("./types").CommunityPostSummary[]>(
    `/community/posts${suffix}`,
    {},
    locale,
  );
}

export function fetchCommunityPost(slug: string, locale?: ContentLocale) {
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
  locale?: ContentLocale,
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

export function fetchRequestProductMeta(locale?: ContentLocale) {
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

export function fetchSellToUsMeta(locale?: ContentLocale) {
  return storefrontFetch<import("./types").SellToUsMeta>(
    "/sell-to-us/meta",
    {},
    locale,
  );
}

export function verifySellToUsInvoice(token: string, invoiceNo: string) {
  return storefrontFetch<import("./types").SellToUsVerifyResult>(
    "/sell-to-us/verify-invoice",
    {
      method: "POST",
      headers: authHeaders(token),
      body: JSON.stringify({ invoice_no: invoiceNo }),
    },
  );
}

export async function submitSellToUsRequest(token: string, form: FormData) {
  return storefrontFetch<import("./types").SellToUsRequestResult>(
    "/sell-to-us/requests",
    {
      method: "POST",
      headers: authHeaders(token),
      body: form,
    },
  );
}

/** Copy a local image URI into a FormData-safe File part (Expo fetch). */
export async function appendSellToUsPhoto(
  form: FormData,
  uri: string,
  index: number,
) {
  const lower = uri.toLowerCase();
  const ext = lower.includes(".png")
    ? "png"
    : lower.includes(".webp")
      ? "webp"
      : "jpg";
  const safeName = `photo-${index}.${ext}`;
  const source = new File(uri);
  const upload = new File(Paths.cache, safeName);
  if (upload.exists) {
    upload.delete();
  }
  await source.copy(upload);
  form.append("photos[]", upload);
}

export function fetchCustomBundleMeta(locale?: ContentLocale, platform?: string) {
  const qs = platform ? `?platform=${encodeURIComponent(platform)}` : "";
  return storefrontFetch<import("./types").CustomBundleMeta>(
    `/custom-bundle/meta${qs}`,
    {},
    locale,
  );
}

export function fetchCustomBundleProducts(
  params: {
    platform: string;
    tab?: string;
    q?: string;
    page?: number;
    per_page?: number;
  },
  locale?: ContentLocale,
) {
  const qs = new URLSearchParams();
  qs.set("platform", params.platform);
  if (params.tab) qs.set("tab", params.tab);
  if (params.q) qs.set("q", params.q);
  if (params.page) qs.set("page", String(params.page));
  if (params.per_page) qs.set("per_page", String(params.per_page));
  return storefrontFetch<ProductSummary[]>(
    `/custom-bundle/products?${qs.toString()}`,
    {},
    locale,
  );
}

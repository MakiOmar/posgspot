/** Digital catalog platform (`4` = PS4, `5` = PS5, `xbox` = Xbox). */
export type DigitalPlatform = "4" | "5" | "xbox";
export type DigitalOfferType = "primary" | "secondary" | "full" | "signin" | "home";
export type DigitalProductType = "game" | "subscription";

/** PlayStation offers. Xbox uses `offersForPlatform`. */
export const DIGITAL_OFFER_TYPES: DigitalOfferType[] = ["primary", "secondary", "full"];
export const XBOX_OFFER_TYPES: DigitalOfferType[] = ["signin", "home", "full"];

export function isXboxPlatform(platform: DigitalPlatform): boolean {
  return platform === "xbox";
}

export function offersForPlatform(platform: DigitalPlatform): DigitalOfferType[] {
  return isXboxPlatform(platform) ? XBOX_OFFER_TYPES : DIGITAL_OFFER_TYPES;
}

export function digitalLineKey(
  platform: DigitalPlatform,
  type: DigitalOfferType,
  gameId: number | string,
): string {
  const prefix = platform === "xbox" ? `xbox_${type}` : `ps${platform}_${type}`;
  return `${prefix}_stock|game:${gameId}`;
}

function offerField(
  platform: DigitalPlatform,
  type: DigitalOfferType,
  suffix: "stock" | "status" | "price",
): string {
  return platform === "xbox" ? `xbox_${type}_${suffix}` : `ps${platform}_${type}_${suffix}`;
}

export interface DigitalReviewItem {
  id: number;
  stars: number;
  comment: string;
  reviewer_name: string;
  avatar_url?: string | null;
  created_at: string | null;
}

export interface DigitalReviewsPayload {
  average: number;
  count: number;
  items: DigitalReviewItem[];
}

function hasOwn(game: Record<string, unknown>, key: string): boolean {
  return Object.prototype.hasOwnProperty.call(game, key);
}

function asNumber(value: unknown): number {
  const n = Number(value);
  return Number.isFinite(n) ? n : 0;
}

/** Cover + Accounts gallery URLs (deduped) for the digital PDP lightbox. */
export function digitalGalleryUrls(
  game: Record<string, unknown>,
  platform: DigitalPlatform,
): string[] {
  const cover =
    platform === "xbox"
      ? String(game.xbox_image_url ?? game.image_url ?? "")
      : platform === "5"
        ? String(game.ps5_image_url ?? game.image_url ?? "")
        : String(game.ps4_image_url ?? game.image_url ?? "");
  const out: string[] = [];
  const seen = new Set<string>();
  const push = (src: string) => {
    const url = src.trim();
    if (!url || seen.has(url)) {
      return;
    }
    seen.add(url);
    out.push(url);
  };
  push(cover);
  const gallery = Array.isArray(game.gallery) ? game.gallery : [];
  for (const row of gallery) {
    if (typeof row === "string") {
      push(row);
      continue;
    }
    if (row && typeof row === "object" && "url" in row) {
      push(String((row as { url?: unknown }).url ?? ""));
    }
  }
  return out;
}

/** Approved reviews summary from Accounts (via storefront proxy). */
export function digitalReviewsFromGame(game: Record<string, unknown>): DigitalReviewsPayload {
  const raw = game.reviews;
  if (!raw || typeof raw !== "object") {
    return { average: 0, count: 0, items: [] };
  }
  const reviews = raw as Record<string, unknown>;
  const itemsRaw = Array.isArray(reviews.items) ? reviews.items : [];
  const items: DigitalReviewItem[] = [];
  for (const row of itemsRaw) {
    if (!row || typeof row !== "object") {
      continue;
    }
    const item = row as Record<string, unknown>;
    items.push({
      id: Number(item.id) || 0,
      stars: Math.max(1, Math.min(5, Number(item.stars) || 0)),
      comment: String(item.comment ?? ""),
      reviewer_name: String(item.reviewer_name ?? "Customer"),
      avatar_url:
        typeof item.avatar_url === "string" && item.avatar_url.trim()
          ? item.avatar_url.trim()
          : typeof item.reviewer_avatar_url === "string" && item.reviewer_avatar_url.trim()
            ? item.reviewer_avatar_url.trim()
            : null,
      created_at: item.created_at != null ? String(item.created_at) : null,
    });
  }
  return {
    average: Math.max(0, asNumber(reviews.average)),
    count: Math.max(0, Math.floor(asNumber(reviews.count) || items.length)),
    items,
  };
}

/** First sellable offer (price + enabled). PlayStation: Primary → Secondary → Full. Xbox: Sign-in → Home → Full. */
export function pickDefaultDigitalOffer(
  game: Record<string, unknown>,
  platform: DigitalPlatform,
): DigitalOfferType {
  for (const type of offersForPlatform(platform)) {
    if (digitalOfferEnabled(game, platform, type) && digitalOfferPrice(game, platform, type) > 0) {
      return type;
    }
  }
  return platform === "xbox" ? "signin" : "primary";
}

/**
 * Stock for this platform + offer only. Missing / empty is 0 — never fall back
 * to the other platform or `total_*` aggregates (those caused false "in stock").
 */
export function digitalOfferStock(
  game: Record<string, unknown>,
  platform: DigitalPlatform,
  type: DigitalOfferType,
): number {
  const key = offerField(platform, type, "stock");
  if (!hasOwn(game, key) || game[key] === null || game[key] === "") {
    return 0;
  }
  return Math.max(0, asNumber(game[key]));
}

/** Offer enabled on this platform (Accounts status `1`), not a stock signal. */
export function digitalOfferEnabled(
  game: Record<string, unknown>,
  platform: DigitalPlatform,
  type: DigitalOfferType,
): boolean {
  const key = offerField(platform, type, "status");
  if (hasOwn(game, key) && game[key] !== null && game[key] !== "") {
    const value = game[key];
    return value === true || value === 1 || value === "1";
  }
  // Detail often omits *_full_status — treat price/stock as sellable signal.
  if (type === "full") {
    return digitalOfferPrice(game, platform, "full") > 0 || digitalOfferStock(game, platform, "full") > 0;
  }
  return false;
}

/** Catalog unit price; generic keys are OK when the platform field is empty. */
export function digitalOfferPrice(
  game: Record<string, unknown>,
  platform: DigitalPlatform,
  type: DigitalOfferType,
): number {
  const specific = asNumber(game[offerField(platform, type, "price")]);
  if (specific > 0) {
    return specific;
  }
  const genericKey =
    type === "secondary"
      ? "secondary_price"
      : type === "full"
        ? "full_price"
        : type === "signin"
          ? "signin_price"
          : type === "home"
            ? "home_price"
            : "primary_price";
  const generic = asNumber(game[genericKey]);
  return generic > 0 ? generic : 0;
}

export function digitalOfferInStock(
  game: Record<string, unknown>,
  platform: DigitalPlatform,
  type: DigitalOfferType,
): boolean {
  return (
    digitalOfferEnabled(game, platform, type) &&
    digitalOfferPrice(game, platform, type) > 0 &&
    digitalOfferStock(game, platform, type) > 0
  );
}

/** List cards: status is already gated by stock on the API. */
export function digitalListGameInStock(game: {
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
}): boolean {
  const rows: Array<[boolean | number | null | undefined, number | string | null | undefined]> = [
    [game.primary_status, game.total_primary_stock],
    [game.secondary_status, game.total_secondary_stock],
    [game.signin_status, game.total_signin_stock],
    [game.home_status, game.total_home_stock],
    [game.full_status, game.total_full_stock],
  ];
  return rows.some(([status, stock]) => {
    const on = status === true || status === 1;
    return on && asNumber(stock) > 0;
  });
}

/** First positive list price across PlayStation and Xbox offers. */
export function digitalListCardPrice(game: {
  primary_price?: number | string | null;
  secondary_price?: number | string | null;
  signin_price?: number | string | null;
  home_price?: number | string | null;
  full_price?: number | string | null;
}): number {
  for (const value of [
    game.primary_price,
    game.secondary_price,
    game.signin_price,
    game.home_price,
    game.full_price,
  ]) {
    const price = asNumber(value);
    if (price > 0) {
      return price;
    }
  }
  return 0;
}

/**
 * Live check-stock after HTTP 200. Do not treat a missing `stock` key as 0 —
 * Accounts often returns `{ is_available: true }` with no quantity.
 */
export function liveCheckStockIsOut(data: {
  is_available?: boolean | number | string;
  stock?: number | string | null;
} | null | undefined): boolean {
  if (!data) {
    return false;
  }
  if (data.is_available === false || data.is_available === 0 || data.is_available === "0") {
    return true;
  }
  if (data.stock === undefined || data.stock === null || data.stock === "") {
    return false;
  }
  const n = Number(data.stock);
  return Number.isFinite(n) && n <= 0;
}

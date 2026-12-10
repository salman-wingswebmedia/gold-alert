export interface UserInfo {
  id: number;
  name: string;
  email: string;
  role: "admin" | "staff";
  mfa_enabled: boolean;
  allowed_ips: string | null;
  last_login_at: string | null;
  last_login_ip: string | null;
}

export interface CaratQuote {
  label: string;
  purity: number;
  per_g: number;
  per_oz: number;
}

export interface MetalRate {
  id: number;
  provider: string;
  xau_gbp_oz: number;
  xag_gbp_oz: number;
  xpt_gbp_oz: number;
  xpd_gbp_oz: number;
  xau_gbp_g: number;
  xag_gbp_g: number;
  xpt_gbp_g: number;
  xpd_gbp_g: number;
  gbp_usd: number;
  gbp_eur: number;
  carat_9_gbp_g: number;
  carat_14_gbp_g: number;
  carat_18_gbp_g: number;
  carat_21_gbp_g: number;
  carat_22_gbp_g: number;
  carat_24_gbp_g: number;
  is_simulated: boolean;
  status: string;
  error_message: string | null;
  fetched_at: string;
  rate_age_seconds: number;
  rate_age_label: string;
  carats: Record<string, CaratQuote>;
}

export interface Deal {
  id: number;
  source_id: number;
  source_name: string;
  source_code: string;
  external_listing_id: string;
  seller_or_house: string | null;
  title: string;
  description: string | null;
  listing_url: string | null;
  image_url: string | null;
  native_currency: string;
  ask_price_native: number;
  ask_price_gbp: number;
  shipping_gbp: number;
  buyer_premium_gbp: number;
  taxes_gbp: number;
  testing_refining_cost_gbp: number;
  other_costs_gbp: number;
  total_cost_gbp: number | null;
  stated_carat: string | null;
  fineness_mark: string | null;
  gross_weight_g: number | null;
  stone_deduction_g: number;
  net_gold_weight_g: number | null;
  purity_evidence: string | null;
  weight_evidence: string | null;
  confidence_status: string;
  confidence_score: number;
  is_plated_suspect: boolean;
  plated_flags: string[];
  has_non_gold_components: boolean;
  non_gold_flags: string[];
  review_reasons: string[];
  fine_gold_grams: number | null;
  melt_value_gbp: number | null;
  refiner_id: number | null;
  refiner_payout_pct: number | null;
  estimated_payout_gbp: number | null;
  estimated_profit_gbp: number | null;
  margin_pct: number | null;
  workflow_status: string;
  is_manually_overridden: boolean;
  staff_notes: string | null;
  alert_sent: boolean;
}

export async function apiFetch<T = any>(path: string, options: RequestInit = {}): Promise<T> {
  const headers: Record<string, string> = {
    Accept: "application/json",
    ...(options.headers as Record<string, string> | undefined),
  };
  if (options.body && !headers["Content-Type"]) {
    headers["Content-Type"] = "application/json";
  }
  const res = await fetch(path, {
    ...options,
    headers,
    credentials: "include",
  });
  const text = await res.text();
  let data: any = {};
  try {
    data = text ? JSON.parse(text) : {};
  } catch {
    throw new Error(`Invalid server response (${res.status})`);
  }
  if (!res.ok) {
    throw new Error(data.detail || data.error || `Request failed (${res.status})`);
  }
  return data as T;
}

export function formatGbp(val: number | null | undefined): string {
  if (val === null || val === undefined || Number.isNaN(Number(val))) return "—";
  return "£" + Number(val).toLocaleString("en-GB", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

export function formatNum(val: number | null | undefined, digits = 2): string {
  if (val === null || val === undefined || Number.isNaN(Number(val))) return "—";
  return Number(val).toLocaleString("en-GB", { minimumFractionDigits: digits, maximumFractionDigits: digits });
}

import * as SecureStore from "expo-secure-store";
import { Platform } from "react-native";

const BASE_URL = (process.env.EXPO_PUBLIC_API_URL || "https://blue-albatross-762783.hostingersite.com/api/v1").replace(/\/+$/, "");
const TOKEN_KEY = "mahamilon_session";

let onUnauthorizedCallback: (() => void) | null = null;
export function setOnUnauthorizedHandler(handler: (() => void) | null) {
  onUnauthorizedCallback = handler;
}

const sessionStore = {
  get: async () => Platform.OS === "web" ? globalThis.localStorage?.getItem(TOKEN_KEY) ?? null : SecureStore.getItemAsync(TOKEN_KEY),
  set: async (value: string) => { if (Platform.OS === "web") globalThis.localStorage?.setItem(TOKEN_KEY, value); else await SecureStore.setItemAsync(TOKEN_KEY, value); },
  remove: async () => { if (Platform.OS === "web") globalThis.localStorage?.removeItem(TOKEN_KEY); else await SecureStore.deleteItemAsync(TOKEN_KEY); }
};

export class ApiError extends Error {
  constructor(message: string, public status: number, public fields?: Record<string, string[]>) {
    super(message);
  }
}

export type MemberAccount = {
  id: number;
  account_no: string;
  certificate_no?: string | null;
  scheme_id: number;
  scheme_name: string;
  scheme_type: "savings" | "rd" | "fd" | string;
  scheme_code?: string;
  deposit_frequency?: string;
  term_months?: number | null;
  principal: number | string;
  balance: number | string;
  status: string;
  onboarding_status?: string;
  share_count: number;
  monthly_commitment: number | string;
  effective_interest_rate: number | string;
  interest_method?: "simple" | "compound" | string;
  maturity_amount?: number | string | null;
  matures_on?: string | null;
  opened_on?: string | null;
  total_due?: number;
  due_count?: number;
};

export type PassbookTransaction = {
  id: number;
  reference: string;
  account_id: number;
  account_no?: string;
  direction: "credit" | "debit";
  amount: number | string;
  description: string;
  status: string;
  posted_at: string | null;
  created_at: string;
  running_balance: number;
};

export type RdInstallment = {
  id: number;
  account_id: number;
  account_no?: string;
  installment_no: number;
  due_on: string;
  amount_due: number | string;
  penalty_due: number | string;
  paid_amount: number | string;
  status: "scheduled" | "due" | "partial" | "paid" | "overdue";
  paid_at?: string | null;
};

export type AccountPassbookData = {
  account: MemberAccount;
  summary: {
    opening_deposit: number;
    current_balance: number;
    total_credits: number;
    total_debits: number;
    transactions_count: number;
  };
  transactions: PassbookTransaction[];
  installments: RdInstallment[];
  rd_summary: {
    total_count: number;
    paid_count: number;
    remaining_count: number;
    due_count: number;
    total_due_amount: number;
    total_paid_amount: number;
    target_amount: number;
    current_balance: number;
    commitment: number;
    frequency: string;
    next_installment?: {
      id: number;
      installment_no: number;
      due_on: string;
      amount_due: number;
      status: string;
    } | null;
  } | null;
};

export type Dashboard = {
  profile: {
    name: string;
    member_no: string;
    phone: string;
    email: string | null;
    address: string;
    nominee: string;
    occupation: string | null;
    kyc_status: string;
    kyc_rejection_note?: string | null;
    total_balance: string;
    savings_balance?: string;
    fd_balance?: string;
    rd_balance?: string;
    rd_due_amount?: number;
    rd_due_count?: number;
    rd_overdue_count?: number;
    loan_due_amount?: number;
    loan_due_count?: number;
    loan_overdue_count?: number;
    next_loan_due_on?: string | null;
    active_accounts: number;
    mcs_score: number;
    maximum_loan: number;
    interest_method?: "simple" | "compound" | string;
  };
  accounts: MemberAccount[];
  payments: any[];
  receipts?: any[];
  loans: any[];
  installments: any[];
  repayments: any[];
  notifications: any[];
  rd_installments?: RdInstallment[];
  profit_earned?: number;
  penalties_due?: number;
  documents?: any[];
  withdrawals?: any[];
  ledger: PassbookTransaction[];
};

async function request<T>(path: string, init: RequestInit = {}, retries = 1): Promise<T> {
  const token = await sessionStore.get();
  const bodyIsForm = init.body instanceof FormData;
  const controller = new AbortController();
  const timeoutId = setTimeout(() => controller.abort(), 18000);

  let response: Response;
  try {
    response = await fetch(`${BASE_URL}${path}`, {
      ...init,
      signal: controller.signal,
      headers: {
        Accept: "application/json",
        ...(bodyIsForm ? {} : { "Content-Type": "application/json" }),
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
        ...init.headers,
      },
    });
  } catch (networkErr: any) {
    clearTimeout(timeoutId);
    if (retries > 0) {
      await new Promise((r) => setTimeout(r, 600));
      return request<T>(path, init, retries - 1);
    }
    const isAbort = networkErr?.name === "AbortError";
    throw new ApiError(
      isAbort
        ? "Server connection timed out. Please check your internet and try again."
        : "Unable to connect to the society server. Check your internet connection and retry.",
      0
    );
  } finally {
    clearTimeout(timeoutId);
  }

  let data: any = null;
  if (response.status !== 204) {
    const rawText = await response.text().catch(() => "");
    try {
      data = rawText ? JSON.parse(rawText) : {};
    } catch {
      data = {
        message: response.ok
          ? "Unexpected server response format."
          : `Server returned HTTP ${response.status}. Please try again shortly.`,
      };
    }
  }

  if (response.status === 401 && path !== "/auth/login") {
    await sessionStore.remove().catch(() => undefined);
    onUnauthorizedCallback?.();
  }

  if (!response.ok) {
    throw new ApiError(data?.message ?? `Request failed (HTTP ${response.status})`, response.status, data?.errors);
  }
  return data as T;
}

export const api = {
  getBaseUrl: () => BASE_URL,
  health: () => request<{ status: string; service: string; database?: string; time?: string }>("/health"),
  login: async (phone: string, mpin: string) => {
    const data = await request<{ token: string }>("/auth/login", {
      method: "POST",
      body: JSON.stringify({ phone, mpin, device_name: Platform.OS === "web" ? "Mahamilon local web" : "Mahamilon mobile app" }),
    });
    await sessionStore.set(data.token);
    return data;
  },
  register: (payload: unknown) => request<{ message: string; member_no: string }>("/auth/register", { method: "POST", body: JSON.stringify(payload) }),
  dashboard: () => request<Dashboard>("/dashboard"),
  schemes: () => request<any[]>("/schemes"),
  getReceipts: () => request<{ data: any[]; total: number }>("/receipts"),
  openAccount: (scheme_id: number, opening_deposit: number, share_count: number) =>
    request("/accounts", { method: "POST", body: JSON.stringify({ scheme_id, opening_deposit, share_count }) }),
  getAccountPassbook: (id: number) => request<AccountPassbookData>(`/accounts/${id}/passbook`),
  submitPayment: async (id: number, utr: string, receipt?: { uri: string; name: string; mimeType?: string }) => {
    const form = new FormData();
    form.append("utr", utr);
    if (receipt) {
      if (Platform.OS === "web") {
        const blob = await fetch(receipt.uri).then((response) => response.blob());
        form.append("receipt", blob, receipt.name);
      } else {
        form.append("receipt", { uri: receipt.uri, name: receipt.name, type: receipt.mimeType ?? "application/octet-stream" } as any);
      }
    }
    return request(`/payments/${id}/submit`, { method: "POST", body: form });
  },
  applyLoan: (payload: unknown) => request("/loans", { method: "POST", body: JSON.stringify(payload) }),
  respondToLoanOffer: (id: number, decision: "accept" | "decline") =>
    request(`/loans/${id}/offer-response`, { method: "POST", body: JSON.stringify({ decision }) }),
  submitLoanRepayment: (
    id: number,
    amount: number,
    utr: string,
    payment_type: "regular_emi" | "interest_only" | "part_payment" = "regular_emi"
  ) =>
    request(`/loans/${id}/repayments`, {
      method: "POST",
      body: JSON.stringify({ amount, utr, payment_type })
    }),
  markNotificationRead: (id: number) => request(`/notifications/${id}/read`, { method: "POST" }),
  uploadKyc: async (type: string, asset: { uri: string; name: string; mimeType?: string }) => {
    const form = new FormData();
    form.append("type", type);
    if (Platform.OS === "web") {
      const blob = await fetch(asset.uri).then((response) => response.blob());
      form.append("document", blob, asset.name);
    } else {
      form.append("document", { uri: asset.uri, name: asset.name, type: asset.mimeType ?? "application/octet-stream" } as any);
    }
    return request<{ message: string }>("/kyc", { method: "POST", body: form });
  },
  logout: async () => {
    try {
      await request("/auth/logout", { method: "POST" });
    } finally {
      await sessionStore.remove();
    }
  },
  hasSession: async () => Boolean(await sessionStore.get()),
};

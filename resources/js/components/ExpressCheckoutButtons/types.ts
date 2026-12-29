/** The wallet buttons' script, loaded from the payment portal. */
export interface ExpressCheckoutHandler {
  load: (
    containerId: string,
    sessionToken: string,
    options: { onError: (error: unknown) => void; onCancel: (cancellation: unknown) => void },
  ) => void;
}

/** The middleware passes the shop's answer on as it is, which may or may not be wrapped in `data`. */
export type ShopAnswer<T> = (T & { data?: undefined }) | { data: T };

/** The middleware methods that Express Checkout adds, see apps/server/middleware.config.ts. */
export interface ExpressCheckoutApi {
  walleeRegisterReturnContext: (params: { originUrl: string; lang: string }) => Promise<unknown>;
  walleeCreateExpressSession: () => Promise<ShopAnswer<ExpressCheckoutSession> | undefined>;
  walleeCompleteExpressCheckout: (params: {
    sessionUuid: string;
  }) => Promise<ShopAnswer<ExpressCheckoutResult> | undefined>;
}

export interface ExpressCheckoutSession {
  sessionToken: string | null;
  scriptUrl?: string;
  /** Why there is no token, for the browser console. */
  reason?: string;
  /** The shop is busy with another request for the same cart, ask again. */
  retry?: boolean;
}

export interface ExpressCheckoutResult {
  status: 'redirect' | 'failed' | 'pending';
  redirectUrl?: string;
}

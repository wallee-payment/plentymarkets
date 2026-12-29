<template>
  <div v-show="!isHidden" ref="wrapper" data-testid="express-checkout-buttons">
    <!-- A new element for each session: the buttons of an outdated cart must not stay on the page. -->
    <div :id="containerId" :key="containerId" />
  </div>
</template>

<script setup lang="ts">
import { useDebounceFn, useIntersectionObserver } from '@vueuse/core';
import type { ExpressCheckoutApi, ExpressCheckoutHandler, ExpressCheckoutSession } from './types';

/** How far outside the viewport the buttons may be when their session is requested. */
const PRELOAD_MARGIN = '200px 0px';

/** Several quick cart changes request one new session. */
const CART_CHANGE_DELAY_MS = 500;

/** The shop creates one session per cart at a time, e.g. while the cart is open in two tabs. */
const MAX_ATTEMPTS = 10;
const RETRY_DELAY_MS = 1000;

const { data: cart } = useCart();
const { fetchSession } = useFetchSession();
const { locale } = useI18n();

const wrapper = ref<HTMLElement | null>(null);
const isHidden = ref(false);
const sessionNumber = ref(0);
const containerId = computed(() => `express-checkout-${sessionNumber.value}`);

/** Everything the session was created from. A change makes the session, and its buttons, outdated. */
const cartSignature = computed(() =>
  JSON.stringify([
    cart.value?.currency,
    cart.value?.itemSum,
    cart.value?.couponCode,
    cart.value?.couponDiscount,
    cart.value?.items?.map((item) => [item.id, item.variationId, item.quantity, item.price]),
  ]),
);

const getHandler = () => (window as { ExpressCheckoutHandler?: ExpressCheckoutHandler }).ExpressCheckoutHandler;

const loadHandler = async (scriptUrl: string): Promise<ExpressCheckoutHandler> => {
  if (!getHandler()) {
    await new Promise<void>((resolve, reject) => {
      const script = document.createElement('script');
      script.src = scriptUrl;
      script.async = true;
      script.addEventListener('load', () => resolve());
      script.addEventListener('error', () => {
        script.remove();
        reject(new Error('The Express Checkout script did not load'));
      });
      document.head.append(script);
    });
  }
  const handler = getHandler();
  if (!handler) {
    throw new Error('The Express Checkout script defines no handler');
  }
  return handler;
};

/** Standard checkout stays on the page, so a wallet that is not available is no error for the customer. */
const hide = (session: number, error: unknown) => {
  if (session === sessionNumber.value) {
    isHidden.value = true;
    // eslint-disable-next-line no-console
    console.error('[wallee] Express Checkout is unavailable:', error);
  }
};

/** Returns nothing when the cart has changed while waiting. */
const createSession = async (sdk: ExpressCheckoutApi, session: number): Promise<ExpressCheckoutSession | undefined> => {
  for (let attempt = 1; session === sessionNumber.value; attempt++) {
    const response = await sdk.walleeCreateExpressSession();
    const created = response?.data ?? response;
    if (!created?.retry || attempt === MAX_ATTEMPTS) {
      return created;
    }
    await new Promise((resolve) => setTimeout(resolve, RETRY_DELAY_MS));
  }
  return undefined;
};

const loadButtons = async () => {
  const session = ++sessionNumber.value;
  isHidden.value = false;
  try {
    const sdk = useSdk().plentysystems as unknown as ExpressCheckoutApi;
    // The shop needs the address of this PWA before it can create a session that returns here.
    await sdk.walleeRegisterReturnContext({ originUrl: window.location.origin, lang: locale.value });
    // The shop switches the cart to each delivery country and back to calculate the delivery costs. The page may
    // have loaded the cart in between, with the costs of another country, so load it again.
    const created = await createSession(sdk, session).finally(() => void fetchSession());
    if (!created?.sessionToken || !created.scriptUrl) {
      // Express Checkout is switched off, or not possible for this cart.
      if (session === sessionNumber.value) {
        isHidden.value = true;
        // eslint-disable-next-line no-console
        console.info(`[wallee] Express Checkout is not offered: ${created?.reason ?? 'unknown reason'}`);
      }
      return;
    }
    const handler = await loadHandler(created.scriptUrl);
    if (session !== sessionNumber.value) {
      return;
    }
    await nextTick();
    handler.load(containerId.value, created.sessionToken, {
      onError: (error) => hide(session, error),
      onCancel: () => {},
    });
  } catch (error) {
    hide(session, error);
  }
};

const { stop } = useIntersectionObserver(
  wrapper,
  ([entry]) => {
    if (entry?.isIntersecting) {
      stop();
      loadButtons();
    }
  },
  { rootMargin: PRELOAD_MARGIN },
);

const reloadButtons = useDebounceFn(loadButtons, CART_CHANGE_DELAY_MS);

watch(cartSignature, () => {
  if (sessionNumber.value > 0) {
    // Remove the outdated buttons at once, and ignore a session that is still being created.
    sessionNumber.value++;
    reloadButtons();
  }
});

onBeforeUnmount(() => {
  sessionNumber.value++;
});
</script>

<style>
/*
 * The wallet window opens inside this component. A sticky column around it, like the one of the cart
 * page, would keep the window below other parts of the page, which then catch the clicks.
 */
[class*='sticky']:has(#express-checkout-overlay) {
  z-index: 9999;
}
</style>

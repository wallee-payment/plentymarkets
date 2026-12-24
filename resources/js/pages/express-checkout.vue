<template>
  <NuxtLayout name="checkout" :heading="t('common.labels.checkout')">
    <div class="flex justify-center pt-24 pb-32" data-testid="express-checkout-page">
      <SfLoaderCircular size="2xl" />
    </div>
  </NuxtLayout>
</template>

<script setup lang="ts">
import { SfLoaderCircular } from '@storefront-ui/vue';
import type { Locale } from '#i18n';
import type { ExpressCheckoutApi, ExpressCheckoutResult } from '~/components/ExpressCheckoutButtons/types';

/**
 * The wallet returns the customer to this page. It places the order, then goes on to wherever the
 * shop says: 3-D Secure, the confirmation page, or back to the cart when nothing was charged.
 */
defineI18nRoute({
  locales: process.env.LANGUAGELIST?.split(',') as Locale[],
});

definePageMeta({ pageType: 'static' });

/** Another request may still be placing the order, e.g. after a reload. */
const MAX_ATTEMPTS = 15;
const RETRY_DELAY_MS = 2000;

const props = withDefaults(defineProps<{ failedText?: string; pendingText?: string }>(), {
  failedText: 'Your payment could not be completed and nothing was charged. Please try again.',
  pendingText: 'Your payment is still being processed. Please check your emails before you order again.',
});

const route = useRoute();
const localePath = useLocalizedPath();
const { send } = useNotification();
const { fetchSession } = useFetchSession();

/** Asking again is safe: the shop places one order for a session, however often it is asked. */
const complete = async (sessionUuid: string): Promise<ExpressCheckoutResult> => {
  const sdk = useSdk().plentysystems as unknown as ExpressCheckoutApi;
  for (let attempt = 1; attempt <= MAX_ATTEMPTS; attempt++) {
    try {
      const response = await sdk.walleeCompleteExpressCheckout({ sessionUuid });
      const result = response?.data ?? response;
      if (result?.status && result.status !== 'pending') {
        return result;
      }
    } catch (error) {
      // eslint-disable-next-line no-console
      console.error('[wallee] Express Checkout could not be completed yet:', error);
    }
    await new Promise((resolve) => setTimeout(resolve, RETRY_DELAY_MS));
  }
  return { status: 'pending' };
};

onMounted(async () => {
  const sessionUuid = String(route.query.sessionUuid ?? '');
  const result: ExpressCheckoutResult = sessionUuid ? await complete(sessionUuid) : { status: 'failed' };

  if (result.status === 'redirect' && result.redirectUrl) {
    window.location.replace(result.redirectUrl);
    return;
  }

  send({ type: 'negative', message: result.status === 'pending' ? props.pendingText : props.failedText });
  await fetchSession();
  await navigateTo(localePath(paths.cart), { replace: true });
});
</script>

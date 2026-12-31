/**
 * WooCommerce omits untouched optional checkboxes from the Store API request.
 * At validation, supply the missing value only for a choice shown to this buyer.
 * Missing fields (including express checkout) must stay missing.
 */
type CheckoutWindow = Window & {
  wc?: {
    blocksCheckoutEvents?: {
      checkoutEvents?: { onCheckoutValidation?: (callback: () => boolean) => void };
    };
  };
  wp?: {
    data?: {
      select: (store: string) =>
        | {
            getAdditionalFields?: () => Record<string, unknown>;
          }
        | undefined;
      dispatch: (store: string) =>
        | {
            setAdditionalFields?: (fields: Record<string, unknown>) => void;
          }
        | undefined;
    };
  };
};

const { wc, wp } = window as CheckoutWindow;
const checkout = "wc/store/checkout";
const key = "segmentflow/refuse-sms";

wc?.blocksCheckoutEvents?.checkoutEvents?.onCheckoutValidation?.(() => {
  const input = document.querySelector<HTMLInputElement>("input#order-segmentflow-refuse-sms");
  if (
    !input ||
    input.disabled ||
    input.closest('[hidden], [inert], [aria-hidden="true"]') ||
    !input.getClientRects().length ||
    getComputedStyle(input).visibility !== "visible"
  ) {
    return true;
  }

  const fields = wp?.data?.select(checkout)?.getAdditionalFields?.();
  if (fields && fields[key] === undefined) {
    wp?.data?.dispatch(checkout)?.setAdditionalFields?.({ ...fields, [key]: input.checked });
  }
  return true;
});

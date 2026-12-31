import { afterEach, expect, it, vi } from "vitest";

const key = "segmentflow/refuse-sms";
afterEach(() => {
  vi.unstubAllGlobals();
  vi.resetModules();
});

it.each([
  ["untouched", false, true, undefined, false],
  ["declined", true, true, undefined, true],
  ["hidden", false, false, undefined, undefined],
  ["hidden ancestor", false, true, undefined, undefined],
  ["disabled", false, true, undefined, undefined],
  ["missing", null, false, undefined, undefined],
  ["existing refusal", false, true, true, undefined],
  ["already submitted", false, true, false, undefined],
] as const)(
  "handles the %s checkout field",
  async (scenario, checked, visible, value, expected) => {
    const setAdditionalFields = vi.fn();
    const onCheckoutValidation = vi.fn();
    vi.stubGlobal("window", {
      wc: { blocksCheckoutEvents: { checkoutEvents: { onCheckoutValidation } } },
      wp: {
        data: {
          select: () => ({ getAdditionalFields: () => ({ other: 1, [key]: value }) }),
          dispatch: () => ({ setAdditionalFields }),
        },
      },
    });
    vi.stubGlobal("document", {
      querySelector: () =>
        checked === null
          ? null
          : {
              checked,
              disabled: scenario === "disabled",
              closest: () => (scenario === "hidden ancestor" ? {} : null),
              getClientRects: () => (visible ? [{}] : []),
            },
    });
    vi.stubGlobal("getComputedStyle", () => ({ visibility: "visible" }));
    await import("../sms-checkout");
    const validate = onCheckoutValidation.mock.calls[0]?.[0];
    expect(validate()).toBe(true);
    if (expected === undefined) expect(setAdditionalFields).not.toHaveBeenCalled();
    else expect(setAdditionalFields).toHaveBeenCalledWith({ other: 1, [key]: expected });
  },
);

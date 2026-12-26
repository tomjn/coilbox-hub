import { expect, test, vi } from "vitest";

/** A stand-in element with only what the picker touches. */
function element(extra: Record<string, unknown> = {}) {
  const attributes = new Map<string, string>();
  const listeners = new Map<string, (event: unknown) => void>();
  const classes = new Set<string>();
  const made = {
    children: [] as unknown[],
    dataset: {},
    value: "",
    classList: {
      add: (name: string) => classes.add(name),
      remove: (name: string) => classes.delete(name),
      toggle: (name: string, on: boolean) => (on ? classes.add(name) : classes.delete(name)),
    },
    setAttribute: (name: string, value: string) => attributes.set(name, value),
    getAttribute: (name: string) => attributes.get(name) ?? null,
    removeAttribute: (name: string) => attributes.delete(name),
    addEventListener: (type: string, listener: (event: unknown) => void) => listeners.set(type, listener),
    append: () => {},
    replaceChildren(...children: unknown[]) {
      made.children = children;
    },
    cloneNode: () => element(),
    scrollIntoView: () => {},
    fire: (type: string, event: unknown = {}) => listeners.get(type)?.(event),
    ...extra,
  };
  return made;
}

test("the arrow keys leave a closed list alone", async () => {
  const input = element();
  const box = element({ checked: false });
  const label = element({
    dataset: { game: "BAR", name: "Beyond All Reason" },
    querySelector: (selector: string) => (selector === "[data-logo]" ? element() : box),
  });
  const parts: Record<string, unknown> = {
    "[data-picker-search]": element(),
    "[data-picker-list]": element({ querySelectorAll: () => [label] }),
    '[role="combobox"]': input,
    '[role="listbox"]': element(),
    "[data-picker-chips]": element(),
    "[data-picker-none]": element(),
  };
  const root = element({ querySelector: (selector: string) => parts[selector] });
  vi.stubGlobal("document", { querySelectorAll: () => [root], createElement: () => element() });
  await import("./gamePicker");

  const press = (key: string) => {
    const preventDefault = vi.fn();
    input.fire("keydown", { key, preventDefault });
    return preventDefault;
  };
  input.value = "beyond";
  input.fire("input");
  expect(press("ArrowDown")).toHaveBeenCalled();

  press("Escape");
  expect(press("ArrowDown")).not.toHaveBeenCalled();
  expect(press("ArrowUp")).not.toHaveBeenCalled();
  expect(input.getAttribute("aria-activedescendant")).toBeNull();
});

/**
 * The unit compare box's suggestions. The page carries no list of units. The
 * box is a plain GET form that works with no script, and this fills its
 * datalist from the suggestions address as somebody types.
 *
 * Each input event sends a request and aborts the one before it, so a slow
 * answer to an earlier keystroke never replaces a newer one. The counter also
 * checks a reply that arrived as its request was being aborted.
 */

interface Suggestion {
  name: string;
  label: string;
}

function setUp(input: HTMLInputElement): void {
  const address = input.dataset.compareSuggestions;
  const list = input.list;
  if (!address || !list) {
    return;
  }

  let latest = 0;
  let pending: AbortController | null = null;

  input.addEventListener("input", () => {
    latest += 1;
    const sent = latest;
    pending?.abort();
    const controller = new AbortController();
    pending = controller;
    const url = new URL(address, window.location.href);
    url.searchParams.set("q", input.value);
    // The answer is the same for everybody, so no cookie goes with it.
    fetch(url, { credentials: "omit", signal: controller.signal })
      .then((response) => (response.ok ? (response.json() as Promise<Suggestion[]>) : []))
      .then((units) => {
        if (sent !== latest) {
          return;
        }
        list.replaceChildren(
          ...units.map((unit) => {
            const option = document.createElement("option");
            option.value = unit.name;
            option.label = unit.label;
            return option;
          }),
        );
      })
      // Suggestions are a convenience. The form still submits what was typed, and an abort lands here too.
      .catch(() => {});
  });
}

document.querySelectorAll<HTMLInputElement>("input[data-compare-suggestions]").forEach(setUp);

// Makes this file a module, so its names do not clash with other entry files.
export {};

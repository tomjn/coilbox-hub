import { sendGameImage } from "./imageUpload";

/**
 * The parts of a game's edit page that need the browser: the two ordered
 * lists, from the Next app's `DownloadSourcesForm.tsx` and
 * `ConquestFactionsForm.tsx`, and the picture uploads, from `GameImageForm.tsx`.
 *
 * Each list is held here and written into one hidden JSON field on every
 * change, because order is part of what it means and parallel fields would
 * only be zipped back into the same shape on the server. The rows carry no
 * names, so nothing but that field is posted.
 */

interface Column {
  key: string;
  placeholder: string;
  label: (index: number) => string;
  wrapper: string;
  /** A visible label over the box, for rows whose placeholders alone do not say what each box is. */
  heading?: string;
  maxLength?: number;
  pattern?: string;
}

interface ListKind {
  max: number;
  noun: string;
  empty: string;
  rowClass: string;
  blank: () => Record<string, string>;
  fromStored: (stored: Record<string, unknown>) => Record<string, string>;
  toPayload: (rows: Record<string, string>[]) => string;
  /** The controls one row shows, which for a download depend on its kind. */
  columns: (row: Record<string, string>) => Column[];
  select?: { key: string; heading: string; label: (index: number) => string; wrapper: string; options: [string, string][] };
}

const text = (value: unknown): string => (typeof value === "string" ? value : "");

/** What the value box and the detail box ask for, per kind of download. */
const PROMPTS: Record<string, { heading: string; value: string; detailHeading: string; detail: string | null }> = {
  rapid: { heading: "Rapid tag", value: "metalfactions:stable", detailHeading: "", detail: null },
  url: { heading: "Address", value: "https://example.com/game.sdz", detailHeading: "Filename", detail: "Save as, e.g. game.sdz" },
  github: { heading: "Repository", value: "owner/repo", detailHeading: "Release file", detail: "Release file, e.g. TAP_v4" },
};

const GAME_DOWNLOADS: ListKind = {
    max: 12,
    noun: "source",
    empty: "No download sources yet.",
    // Each source is its own box on a phone, with the fields stacked. From
    // sm up it is one row, the labels above the boxes and the buttons level
    // with the bottom of the fields.
    rowClass:
      "flex flex-col gap-3 rounded-md border border-neutral-700 p-3 sm:flex-row sm:flex-wrap sm:items-end sm:gap-2 sm:rounded-none sm:border-0 sm:p-0",
    blank: () => ({ kind: "rapid", value: "", asset: "", filename: "" }),
    fromStored: (stored) => ({
      kind: text(stored.kind) || "rapid",
      value: text(stored.value),
      asset: text(stored.asset),
      filename: text(stored.filename),
    }),
    toPayload: (rows) =>
      JSON.stringify(
        rows
          .filter((row) => row.value.trim() !== "")
          .map((row) => ({
            kind: row.kind,
            value: row.value.trim(),
            asset: row.asset.trim(),
            filename: row.filename.trim(),
          })),
      ),
    select: {
      key: "kind",
      heading: "Kind",
      label: (index) => `Source ${index + 1} kind`,
      // The width sits on a wrapper because every control carries w-full.
      wrapper: "w-full sm:w-32 sm:shrink-0",
      options: [
        ["rapid", "Rapid tag"],
        ["url", "Address"],
        ["github", "GitHub repo"],
      ],
    },
    // A github source wants part of a release file's name and a url source the
    // name to save as. Different questions, so the box is relabelled rather
    // than shared. Text typed under one kind is kept if the kind changes back.
    columns: (row) => {
      const prompt = PROMPTS[row.kind] ?? PROMPTS.rapid;
      const columns: Column[] = [
        {
          key: "value",
          heading: prompt.heading,
          placeholder: prompt.value,
          label: (index) => `Source ${index + 1} tag, address or repo`,
          wrapper: "w-full sm:min-w-32 sm:flex-1 sm:basis-0",
          maxLength: 512,
        },
      ];
      if (prompt.detail) {
        const url = row.kind === "url";
        columns.push({
          key: url ? "filename" : "asset",
          heading: prompt.detailHeading,
          placeholder: prompt.detail,
          label: (index) => (url ? `Source ${index + 1} filename to save as` : `Source ${index + 1} release file`),
          wrapper: "w-full sm:w-32 sm:shrink-0",
          maxLength: 256,
        });
      }
      return columns;
    },
};

/** A map's sources: the same rows with no rapid tag, since a map has none. */
const MAP_DOWNLOADS: ListKind = {
  ...GAME_DOWNLOADS,
  blank: () => ({ kind: "url", value: "", asset: "", filename: "" }),
  fromStored: (stored) => ({ ...GAME_DOWNLOADS.fromStored(stored), kind: text(stored.kind) || "url" }),
  select: {
    ...GAME_DOWNLOADS.select!,
    options: [
      ["url", "Address"],
      ["github", "GitHub repo"],
    ],
  },
  columns: (row) =>
    GAME_DOWNLOADS.columns(row).map((column) => {
      if (column.key === "value") {
        return {
          ...column,
          placeholder: row.kind === "url" ? "https://example.com/map.sd7" : column.placeholder,
          label: (index) => `Source ${index + 1} address or repo`,
        };
      }
      return column.key === "filename" ? { ...column, placeholder: "Save as, e.g. map.sd7" } : column;
    }),
};

const LISTS: Record<string, ListKind> = {
  downloads: GAME_DOWNLOADS,
  "map-downloads": MAP_DOWNLOADS,
  factions: {
    max: 12,
    noun: "faction",
    empty: "No factions named yet.",
    // Wraps on a phone, so the name gets a line of its own.
    rowClass: "flex flex-wrap items-end gap-2",
    blank: () => ({ name: "", color: "", side: "" }),
    fromStored: (stored) => ({ name: text(stored.name), color: text(stored.color), side: text(stored.side) }),
    toPayload: (rows) =>
      JSON.stringify(
        rows
          .map((row) => ({ name: row.name.trim(), color: row.color.trim(), side: row.side.trim() }))
          .filter((faction) => faction.name !== "")
          .map((faction) => ({
            name: faction.name,
            ...(faction.color ? { color: faction.color } : {}),
            ...(faction.side ? { side: faction.side } : {}),
          })),
      ),
    columns: () => [
      { key: "name", heading: "Name", placeholder: "Faction name", label: (i) => `Faction ${i + 1} name`, wrapper: "min-w-40 flex-1 basis-full sm:basis-0", maxLength: 256 },
      { key: "color", heading: "Colour", placeholder: "#rrggbb", label: (i) => `Faction ${i + 1} colour`, wrapper: "w-28", pattern: "^#[0-9a-fA-F]{6}$" },
      { key: "side", heading: "In-game side", placeholder: "Optional", label: (i) => `Faction ${i + 1} in-game side`, wrapper: "min-w-28 flex-1 sm:w-32 sm:flex-none", maxLength: 64 },
    ],
  },
};

function element<K extends keyof HTMLElementTagNameMap>(tag: K, className = ""): HTMLElementTagNameMap[K] {
  const made = document.createElement(tag);
  if (className) made.className = className;
  return made;
}

function listEditor(root: HTMLElement): void {
  const kind = LISTS[root.dataset.listEditor ?? ""];
  const container = root.querySelector<HTMLElement>("[data-rows]");
  const payload = root.querySelector<HTMLInputElement>("[data-payload]");
  const add = root.querySelector<HTMLButtonElement>("[data-add]");
  if (!kind || !container || !payload || !add) return;
  const control = root.dataset.controlClass ?? "";
  const rowButton = root.dataset.rowButtonClass ?? "";

  let stored: unknown = [];
  try {
    stored = JSON.parse(payload.value || "[]");
  } catch {
    stored = [];
  }
  let rows = (Array.isArray(stored) ? stored : [])
    .filter((entry): entry is Record<string, unknown> => typeof entry === "object" && entry !== null)
    .map(kind.fromStored);

  const save = () => {
    payload.value = kind.toPayload(rows);
    add.disabled = rows.length >= kind.max;
  };

  const render = (focus?: { index: number; action: string }) => {
    container.replaceChildren();
    rows.forEach((row, index) => {
      const line = element("div", kind.rowClass);
      if (kind.select) {
        const { key, heading, label, wrapper, options } = kind.select;
        const box = element("label", `${wrapper} flex flex-col gap-1`);
        const words = element("span", "text-sm text-neutral-400");
        words.textContent = heading;
        box.append(words);
        const select = element("select", control);
        select.setAttribute("aria-label", label(index));
        for (const [value, name] of options) {
          const option = element("option");
          option.value = value;
          option.textContent = name;
          select.append(option);
        }
        select.value = row[key];
        select.addEventListener("change", () => {
          row[key] = select.value;
          save();
          render({ index, action: "select" });
        });
        box.append(select);
        line.append(box);
      }
      for (const column of kind.columns(row)) {
        // A labelled box is a label element, so a click on its words focuses the input.
        const box = column.heading ? element("label", `${column.wrapper} flex flex-col gap-1`) : element("div", column.wrapper);
        if (column.heading) {
          const words = element("span", "text-sm text-neutral-400");
          words.textContent = column.heading;
          box.append(words);
        }
        const input = element("input", control);
        input.value = row[column.key];
        input.placeholder = column.placeholder;
        input.setAttribute("aria-label", column.label(index));
        if (column.maxLength) input.maxLength = column.maxLength;
        if (column.pattern) input.pattern = column.pattern;
        input.addEventListener("input", () => {
          row[column.key] = input.value;
          save();
        });
        box.append(input);
        line.append(box);
      }
      // The row's buttons wrap as one group, so none is left alone on a line.
      const actions = element("div", "flex shrink-0 gap-2");
      const button = (name: string, label: string, disabled: boolean, act: () => void) => {
        const made = element("button", rowButton);
        made.type = "button";
        made.textContent = name;
        made.disabled = disabled;
        made.dataset.action = name;
        made.setAttribute("aria-label", label);
        made.addEventListener("click", act);
        actions.append(made);
      };
      const move = (delta: number) => {
        const target = index + delta;
        [rows[index], rows[target]] = [rows[target], rows[index]];
        save();
        render({ index: target, action: delta < 0 ? "Up" : "Down" });
      };
      button("Up", `Move ${kind.noun} ${index + 1} up`, index === 0, () => move(-1));
      button("Down", `Move ${kind.noun} ${index + 1} down`, index === rows.length - 1, () => move(1));
      button("Remove", `Remove ${kind.noun} ${index + 1}`, false, () => {
        rows = rows.filter((_, at) => at !== index);
        save();
        render();
        add.focus();
      });
      line.append(actions);
      container.append(line);
    });
    if (rows.length === 0) {
      const empty = element("p", "text-sm text-neutral-400");
      empty.textContent = root.dataset.empty ?? kind.empty;
      container.append(empty);
    }
    // Keep the keyboard where it was after a row moves or changes kind.
    if (focus) {
      const line = container.children[focus.index];
      const target =
        focus.action === "select"
          ? line?.querySelector("select")
          : (line?.querySelector(`[data-action="${focus.action}"]:not(:disabled)`) ?? line?.querySelector("input"));
      (target as HTMLElement | null | undefined)?.focus();
    }
  };

  add.addEventListener("click", () => {
    if (rows.length >= kind.max) return;
    rows.push(kind.blank());
    save();
    render();
    (container.lastElementChild?.querySelector("input, select") as HTMLElement | null)?.focus();
  });

  save();
  render();
}

/**
 * A picture upload. A file that needs shrinking or converting is handled in
 * the browser, put back into the file box, and the form is then sent as an
 * ordinary post, so the page reloads with the answer beside the form.
 */
function imageForm(form: HTMLFormElement): void {
  const input = form.querySelector<HTMLInputElement>('input[type="file"]');
  const note = form.querySelector<HTMLInputElement>('input[name="note"]');
  const submit = form.querySelector<HTMLButtonElement>('button[type="submit"]');
  const refusal = form.querySelector<HTMLElement>("[data-refusal]");
  if (!input || !note || !submit || !refusal) return;

  // The game edit page shows the chosen file beside the current picture
  // before it is sent. Pages with no preview box skip this.
  const preview = form.closest("[data-picture]")?.querySelector<HTMLElement>("[data-preview]");
  const previewImage = preview?.querySelector("img");
  let previewUrl = "";
  if (preview && previewImage) {
    input.addEventListener("change", () => {
      if (previewUrl) URL.revokeObjectURL(previewUrl);
      const file = input.files?.[0];
      previewUrl = file && file.type.startsWith("image/") ? URL.createObjectURL(file) : "";
      previewImage.src = previewUrl;
      preview.classList.toggle("hidden", !previewUrl);
      preview.classList.toggle("flex", Boolean(previewUrl));
    });
  }

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    refusal.classList.add("hidden");
    submit.disabled = true;
    submit.textContent = "Uploading…";

    const data = new FormData(form);
    const original = data.get("image");
    const state = await sendGameImage(
      (_previous, sent) => {
        const image = sent.get("image");
        if (image instanceof File && image !== original) {
          const transfer = new DataTransfer();
          transfer.items.add(image);
          input.files = transfer.files;
        }
        note.value = String(sent.get("note") ?? "");
        form.submit();
        // The page is leaving, so there is no answer to wait for.
        return new Promise(() => {});
      },
      null,
      data,
    );

    if (!state.ok) {
      refusal.textContent = state.message;
      refusal.classList.remove("hidden");
    }
    submit.disabled = false;
    submit.textContent = submit.dataset.label ?? "Upload";
  });
}

document.querySelectorAll<HTMLElement>("[data-list-editor]").forEach(listEditor);
document.querySelectorAll<HTMLFormElement>("form[data-game-image]").forEach(imageForm);

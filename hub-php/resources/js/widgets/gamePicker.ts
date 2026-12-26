/**
 * The widget form's game picker (#720). The page renders a checkbox per game,
 * which is what the form posts and what works with no script. This hides that
 * list and drives the same checkboxes from a search field: typing filters the
 * games by name, a result shows the game's logo and description, and picked
 * games show as chips that can be removed.
 */

/** How many matches the list shows at once. Typing more narrows it. */
const SHOWN = 8;

interface Game {
  shortname: string;
  name: string;
  description: string;
  box: HTMLInputElement;
  logo: Element;
}

const fold = (text: string): string => text.toLocaleLowerCase().normalize("NFD").replace(/\p{Diacritic}/gu, "");

function setUp(root: HTMLElement): void {
  const search = root.querySelector<HTMLElement>("[data-picker-search]");
  const list = root.querySelector<HTMLElement>("[data-picker-list]");
  const input = root.querySelector<HTMLInputElement>('[role="combobox"]');
  const results = root.querySelector<HTMLUListElement>('[role="listbox"]');
  const chips = root.querySelector<HTMLUListElement>("[data-picker-chips]");
  const none = root.querySelector<HTMLElement>("[data-picker-none]");
  if (!search || !list || !input || !results || !chips || !none) {
    return;
  }
  const games: Game[] = [...list.querySelectorAll<HTMLElement>("[data-game]")].flatMap((label) => {
    const box = label.querySelector<HTMLInputElement>('input[type="checkbox"]');
    const logo = label.querySelector("[data-logo]");
    return box && logo
      ? [{ shortname: label.dataset.game ?? "", name: label.dataset.name ?? "", description: label.dataset.description ?? "", box, logo }]
      : [];
  });

  let shown: Game[] = [];
  let active = -1;

  const close = (): void => {
    results.classList.add("hidden");
    none.classList.add("hidden");
    input.setAttribute("aria-expanded", "false");
    input.removeAttribute("aria-activedescendant");
    active = -1;
  };

  const highlight = (index: number): void => {
    active = index;
    [...results.children].forEach((option, i) => {
      option.setAttribute("aria-selected", i === index ? "true" : "false");
      option.classList.toggle("bg-neutral-800", i === index);
    });
    const option = results.children[index];
    if (option) {
      input.setAttribute("aria-activedescendant", option.id);
      option.scrollIntoView({ block: "nearest" });
    } else {
      input.removeAttribute("aria-activedescendant");
    }
  };

  const renderChips = (): void => {
    chips.replaceChildren(
      ...games
        .filter((game) => game.box.checked)
        .map((game) => {
          const chip = document.createElement("li");
          chip.className = "flex items-center gap-2 rounded-md border border-neutral-700 bg-card py-1 pl-1 pr-1";
          const name = document.createElement("span");
          name.className = "text-neutral-100";
          name.textContent = game.name;
          const remove = document.createElement("button");
          remove.type = "button";
          remove.className =
            "flex size-6 items-center justify-center rounded text-neutral-400 transition-colors hover:bg-neutral-800 hover:text-white focus-visible:outline-2 focus-visible:outline-neutral-400";
          remove.setAttribute("aria-label", `Remove ${game.name}`);
          remove.textContent = "×";
          remove.addEventListener("click", () => {
            game.box.checked = false;
            renderChips();
            input.focus();
          });
          const logo = game.logo.cloneNode(true) as HTMLElement;
          logo.classList.replace("h-8", "h-6");
          logo.classList.replace("w-12", "w-9");
          chip.append(logo, name, remove);
          return chip;
        }),
    );
  };

  const pick = (game: Game): void => {
    game.box.checked = true;
    input.value = "";
    close();
    renderChips();
    input.focus();
  };

  const renderResults = (): void => {
    const query = fold(input.value.trim());
    if (query === "") {
      close();
      return;
    }
    shown = games
      .filter((game) => !game.box.checked && (fold(game.name).includes(query) || fold(game.shortname).includes(query)))
      .sort((a, b) => Number(!fold(a.name).startsWith(query)) - Number(!fold(b.name).startsWith(query)))
      .slice(0, SHOWN);
    results.replaceChildren(
      ...shown.map((game, index) => {
        const option = document.createElement("li");
        option.id = `widget-game-option-${index}`;
        option.setAttribute("role", "option");
        option.setAttribute("aria-selected", "false");
        option.className = "flex cursor-pointer items-center gap-3 rounded px-2 py-1.5 hover:bg-neutral-800";
        const text = document.createElement("span");
        text.className = "flex min-w-0 flex-col";
        const name = document.createElement("span");
        name.className = "text-neutral-100";
        name.textContent = game.name;
        text.append(name);
        if (game.description !== "") {
          const description = document.createElement("span");
          description.className = "truncate text-neutral-400";
          description.textContent = game.description;
          text.append(description);
        }
        option.append(game.logo.cloneNode(true), text);
        // Pick on mousedown so the field keeps focus.
        option.addEventListener("mousedown", (event) => {
          event.preventDefault();
          pick(game);
        });
        return option;
      }),
    );
    results.classList.toggle("hidden", shown.length === 0);
    none.classList.toggle("hidden", shown.length > 0);
    input.setAttribute("aria-expanded", shown.length > 0 ? "true" : "false");
    highlight(shown.length > 0 ? 0 : -1);
  };

  input.addEventListener("input", renderResults);
  input.addEventListener("focus", renderResults);
  input.addEventListener("blur", close);
  input.addEventListener("keydown", (event) => {
    if (event.key === "ArrowDown" || event.key === "ArrowUp") {
      if (shown.length === 0 || input.getAttribute("aria-expanded") !== "true") {
        return;
      }
      event.preventDefault();
      const step = event.key === "ArrowDown" ? 1 : -1;
      highlight((active + step + shown.length) % shown.length);
    } else if (event.key === "Enter") {
      // Enter in the field picks a game, never submits the form.
      event.preventDefault();
      const game = shown[active];
      if (game && input.getAttribute("aria-expanded") === "true") {
        pick(game);
      }
    } else if (event.key === "Escape" && input.getAttribute("aria-expanded") === "true") {
      event.preventDefault();
      close();
    }
  });

  list.classList.add("hidden");
  search.classList.remove("hidden");
  search.classList.add("flex");
  renderChips();
}

document.querySelectorAll<HTMLElement>("[data-game-picker]").forEach(setUp);

import { expect, test } from "vitest";
import { conquestGalaxy, type GalaxyShape } from "./conquestGalaxy";
import { warpathRun } from "./warpathRun";

const BASE = { seed: 1046, nodeCount: 24, factionCount: 2 };

/** Coilbox names every system `node-<index>`, so naming them all also checks
 * that the rebuild has the same ids. */
function conquest(extra: Record<string, unknown>, systems = 24) {
  const nodeNames = Object.fromEntries(
    Array.from({ length: systems }, (_, i) => [`node-${i}`, `n${i}`]),
  );
  return conquestGalaxy({
    mode: "conquest",
    settings: { ...BASE, nodeCount: systems, nodeNames, ...extra },
  });
}

function digest(shape: GalaxyShape | null): string | null {
  if (!shape) return null;
  const text = JSON.stringify([
    shape.systems.map((s) => [
      s.x.toFixed(6),
      s.y.toFixed(6),
      s.faction,
      s.capital ? 1 : 0,
    ]),
    shape.lanes,
  ]);
  let h = 2166136261;
  for (const c of text) h = Math.imul(h ^ c.charCodeAt(0), 16777619) >>> 0;
  return h.toString(16);
}

// The digests are of what `generateGalaxy` gives at the 1.41.0 tag of
// tomjn/coilbox for the same challenge.
test.each([
  ["no layout", {}, 24, "1dd23c3f"],
  ["loop", { layout: "loop" }, 24, "bd047ea0"],
  ["line", { layout: "line" }, 24, "6c4d73f6"],
  ["grid", { layout: "grid" }, 24, "75140380"],
  ["spiral", { layout: "spiral" }, 24, "ca367899"],
  ["clusters", { layout: "clusters" }, 24, "61caf64f"],
  ["ring", { layout: "ring" }, 24, "d7f5cdba"],
  ["random", { layout: "random" }, 24, "22b49b0"],
  ["a centre start", { startPosition: "centre" }, 24, "5146fbe2"],
  ["160 systems", {}, 160, "aa103207"],
  ["a loop of 160", { layout: "loop" }, 160, "384fb0a8"],
  [
    "a centre start on a grid of 160",
    { layout: "grid", startPosition: "centre" },
    160,
    "230a1913",
  ],
])("draws %s as Coilbox does", (_, extra, systems, expected) => {
  expect(digest(conquest(extra, systems))).toBe(expected);
});

test.each([
  { skin: "territories" },
  { skin: "cities" },
  { layout: "continents" },
  { layout: "somethingNew" },
])("draws no galaxy for %o", (extra) => {
  expect(conquest(extra)).toBeNull();
});

test("still draws a theatre map as a galaxy", () => {
  expect(digest(conquest({ skin: "theatre" }))).toBe("1dd23c3f");
});

test("draws a warpath galaxy and no warpath land map", () => {
  const run = (skin?: string) =>
    warpathRun({
      mode: "warpath",
      settings: { seed: 7, game: { shortname: "g" }, factionId: "f", skin },
    });
  expect(run()).not.toBeNull();
  expect(run("theatre")).not.toBeNull();
  expect(run("territories")).toBeNull();
  expect(run("cities")).toBeNull();
});

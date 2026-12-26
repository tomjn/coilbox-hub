import { hashString, mulberry32, pick } from "./rng";

export type PlanetId =
  | "temperate"
  | "desert"
  | "ice"
  | "red"
  | "moon"
  | "volcanic"
  | "acid";

export const PLANETS: readonly PlanetId[] = [
  "temperate",
  "desert",
  "ice",
  "red",
  "moon",
  "volcanic",
  "acid",
];

export const isPlanetId = (value: unknown): value is PlanetId =>
  typeof value === "string" && (PLANETS as readonly string[]).includes(value);

/** `random` picks from the seed. Anything else that is not a planet id is Temperate. */
export function resolvePlanet(value: unknown, seed: number): PlanetId {
  if (value === "random")
    return pick(mulberry32(hashString(`planet:${seed >>> 0}`)), PLANETS);
  return isPlanetId(value) ? value : "temperate";
}

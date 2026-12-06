import { expect, test } from "vitest";
import { UnitState, type UnitType } from "./track";
import { barOf, barPlace, decloakOf, healthBand, LEAST_BAR_WIDTH, shieldBand, shieldOf } from "./unit-states";

const shielder = { shieldRadius: 300, shieldPower: 2000, decloakDistance: 0 } as UnitType;
const cloaker = { shieldRadius: 0, shieldPower: 0, decloakDistance: 75 } as UnitType;

test("a finished unit at half health draws a half bar", () => {
  const bar = barOf(0.5, 1);
  expect(bar).toEqual({ kind: "health", part: 0.5 });
  const place = barPlace(100, 100, 20, bar!.part, 1);
  expect(place.width).toBe(40);
  expect(place.filled).toBe(20);
  expect(place.x).toBe(80);
  expect(place.z).toBeGreaterThan(120);
});

test("a finished unit at full health or of unknown health draws no bar", () => {
  expect(barOf(1, 1)).toBeNull();
  expect(barOf(null, 1)).toBeNull();
});

test("a unit being built draws its build progress, whatever its health", () => {
  expect(barOf(0.1, 0.25)).toEqual({ kind: "build", part: 0.25 });
  expect(barOf(null, 0)).toEqual({ kind: "build", part: 0 });
});

test("a small mark's bar is widened so it can be read", () => {
  expect(barPlace(0, 0, 2, 1, 2).width).toBe(LEAST_BAR_WIDTH * 2);
});

test("health bars fall into red, amber and green", () => {
  expect([healthBand(0.1), healthBand(0.3), healthBand(0.9)]).toEqual([0, 1, 2]);
});

test("a shield under construction draws no circle", () => {
  expect(shieldOf(shielder, 0.6, 0)).toBeNull();
});

test("a finished shield draws a circle at its radius, coloured by its charge", () => {
  expect(shieldOf(shielder, 1, 0.4)).toEqual({ elmos: 300, charge: 0.4 });
  expect([shieldBand(0, 4), shieldBand(0.4, 4), shieldBand(1, 4)]).toEqual([0, 1, 3]);
});

test("a track before recorder 7, or a unit with no shield, draws no shield circle", () => {
  expect(shieldOf(shielder, 1, null)).toBeNull();
  expect(shieldOf(cloaker, 1, 0)).toBeNull();
  expect(shieldOf(undefined, 1, 1)).toBeNull();
});

test("only a cloaked unit that can be decloaked draws a decloak circle", () => {
  expect(decloakOf(cloaker, UnitState.On | UnitState.Cloaked)).toBe(75);
  expect(decloakOf(cloaker, UnitState.On)).toBeNull();
  expect(decloakOf(cloaker, null)).toBeNull();
  expect(decloakOf(shielder, UnitState.Cloaked)).toBeNull();
});

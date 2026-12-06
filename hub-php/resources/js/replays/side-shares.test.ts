import { expect, test } from "vitest";
import { rate, shares, sumBySide } from "./side-shares";

test("three sides' shares add to exactly 100, as SideBars::shares", () => {
  expect(shares([1100, 1200, 1300])).toEqual([30.56, 33.33, 36.11]);
  expect(shares([1, 1, 1])).toEqual([33.33, 33.33, 33.34]);
  expect(shares([100, 0, 0])).toEqual([100, 0, 0]);
  expect(shares([2, 3, 7]).reduce((a, b) => a + b, 0)).toBe(100);
});

test("a whole of zero draws an empty bar", () => {
  expect(shares([0, 0, 0])).toEqual([0, 0, 0]);
});

test("sides sum their teams, and an unknown amount leaves the side unknown", () => {
  const sideOf = new Map([[0, 0], [1, 0], [2, 1]]);
  expect(sumBySide(new Map([[0, 1], [1, 2], [2, 5]]), sideOf)).toEqual(new Map([[0, 3], [1, 5]]));
  expect(sumBySide(new Map([[0, 1], [1, null], [2, 5]]), sideOf)).toEqual(new Map([[0, null], [1, 5]]));
});

test("production is the amount made over the minute before, as SideBars::rate", () => {
  const series: [number, number][] = [[0, 0], [900, 300], [1800, 900]];
  expect(rate(series, 0, 30)).toBe(0);
  expect(rate(series, 1000, 30)).toBe(600);
  expect(rate(series, 1800, 30)).toBe(900);
  expect(rate([...series, [2700, 2100]], 2700, 30)).toBe(1800);
  expect(rate([], 1800, 30)).toBe(0);
});

/**
 * What the unit map draws about each unit's state (#912): a health bar under a
 * damaged unit, a build bar under one being built, a mark beside a stunned
 * one, and circles for finished shields and cloaked units' decloak range.
 * `units.ts` draws them. This module only decides what to draw and where.
 */
import { UnitState, type UnitType } from "./track";

/**
 * A unit's mark must reach this far from its centre, in CSS pixels, before its
 * bar and stun mark are drawn. At the whole map a class shape reaches 3 to
 * 4.5 and a small icon 4, so bars come in as the reader zooms in, and a
 * crowded army is not covered in bars. Chosen by eye.
 */
export const LEAST_REACH_FOR_BARS = 6;
/** A bar's height, and its gap below the mark, in CSS pixels. Chosen by eye. */
export const BAR_HEIGHT = 2;
export const BAR_GAP = 2;
/** A bar is never shorter than this, in CSS pixels, so a small unit's bar can still be read. */
export const LEAST_BAR_WIDTH = 12;

/** The bar under a unit: build progress while it is being built, else health when below full. */
export type Bar = { kind: "build" | "health"; part: number };

/** `barOf`: the bar for a unit with this health and build progress, or null for a finished unit at full health or of unknown health. */
export function barOf(health: number | null, build: number): Bar | null {
  if (build < 1) return { kind: "build", part: Math.max(build, 0) };
  if (health === null || health >= 1) return null;
  return { kind: "health", part: Math.max(health, 0) };
}

/** Where a bar goes on the canvas: its left edge, top, full width and height, and the width filled. */
export interface BarPlace {
  x: number;
  z: number;
  width: number;
  height: number;
  filled: number;
}

/** `barPlace`: a bar centred under a mark at `x`, `z` reaching `reach` canvas pixels, on a screen of `pixelRatio`. */
export function barPlace(x: number, z: number, reach: number, part: number, pixelRatio: number): BarPlace {
  const width = Math.max(reach * 2, LEAST_BAR_WIDTH * pixelRatio);
  return { x: x - width / 2, z: z + reach + BAR_GAP * pixelRatio, width, height: BAR_HEIGHT * pixelRatio, filled: width * Math.min(Math.max(part, 0), 1) };
}

/** A health bar's colour band: 0 is red, 1 amber and 2 green. Bars are drawn one path a band. */
export function healthBand(part: number): 0 | 1 | 2 {
  return part > 0.5 ? 2 : part > 0.25 ? 1 : 0;
}

/**
 * `shieldOf`: the shield circle of a finished unit, its radius in elmos and its
 * charge from 0 to 1, or null. A unit being built has no working shield, and a
 * track before recorder 7 has no charge, so neither draws one.
 */
export function shieldOf(type: UnitType | undefined, build: number, charge: number | null): { elmos: number; charge: number } | null {
  if (!type || charge === null || build < 1 || type.shieldRadius <= 0 || type.shieldPower <= 0) return null;
  return { elmos: type.shieldRadius, charge: Math.min(Math.max(charge, 0), 1) };
}

/** A shield circle's colour band, from `SHIELD_BANDS` bands: 0 is nearly empty and the last is full. */
export function shieldBand(charge: number, bands: number): number {
  return Math.min(Math.floor(charge * bands), bands - 1);
}

/** `decloakOf`: the decloak radius in elmos of a cloaked unit, or null. */
export function decloakOf(type: UnitType | undefined, flags: number | null): number | null {
  if (!type || flags === null || (flags & UnitState.Cloaked) === 0 || type.decloakDistance <= 0) return null;
  return type.decloakDistance;
}

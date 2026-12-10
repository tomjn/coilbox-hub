import { expect, test } from 'vitest';
import { nearestIndex, xPercent, yPercent } from './trend';

test('nearestIndex picks the closest point and stays inside the chart', () => {
    expect(nearestIndex(0, 5)).toBe(0);
    expect(nearestIndex(0.3, 5)).toBe(1);
    expect(nearestIndex(0.4, 5)).toBe(2);
    expect(nearestIndex(1, 5)).toBe(4);
    expect(nearestIndex(-0.2, 5)).toBe(0);
    expect(nearestIndex(1.3, 5)).toBe(4);
    expect(nearestIndex(0.8, 1)).toBe(0);
});

test('xPercent spreads points edge to edge and centres a lone point', () => {
    expect(xPercent(0, 5)).toBe(0);
    expect(xPercent(2, 5)).toBe(50);
    expect(xPercent(4, 5)).toBe(100);
    expect(xPercent(0, 1)).toBe(50);
});

test('yPercent puts the peak at the top and zero at the bottom', () => {
    expect(yPercent(20, 20)).toBe(0);
    expect(yPercent(0, 20)).toBe(100);
    expect(yPercent(5, 20)).toBe(75);
    expect(yPercent(0, 0)).toBe(100);
});

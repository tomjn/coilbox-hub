// Hover and keyboard reading for the server-drawn trend charts on the allowances page.
// The component puts each chart's figures in `data-trend`. This adds a crosshair, a dot on
// top of each layer and a tooltip with the date and every layer's value at that point.

export type TrendLine = { name: string; colour: string; values: number[] };
export type TrendData = { dates: string[]; peak: number; lines: TrendLine[]; total: number[] | null };

/** The point nearest a position across the chart, given as 0 at the left to 1 at the right. */
export function nearestIndex(fraction: number, count: number): number {
    if (count <= 1) return 0;
    return Math.min(count - 1, Math.max(0, Math.round(fraction * (count - 1))));
}

/** Where a point sits across the chart, in percent. A lone point is drawn flat across the chart, so its dot goes in the middle. */
export function xPercent(index: number, count: number): number {
    return count <= 1 ? 50 : (index / (count - 1)) * 100;
}

/** Where a value sits down the chart, in percent from the top. */
export function yPercent(value: number, peak: number): number {
    return (1 - value / Math.max(1, peak)) * 100;
}

/** The top of a layer at a point: its own value added to every layer below it. */
export function stackedTop(lines: TrendLine[], layer: number, index: number): number {
    return lines.slice(0, layer + 1).reduce((sum, line) => sum + (line.values[index] ?? 0), 0);
}

function row(colour: string | null, name: string, value: number): HTMLElement {
    const item = document.createElement('li');
    item.className = 'flex items-center gap-1.5';
    if (colour) {
        const swatch = document.createElement('span');
        swatch.className = 'inline-block size-2 rounded-full';
        swatch.style.background = colour;
        item.append(swatch);
    }
    const text = document.createElement('span');
    text.className = colour ? 'tabular-nums' : 'tabular-nums font-medium text-neutral-100';
    text.textContent = `${name}: ${value.toLocaleString('en-GB')}`;
    item.append(text);
    return item;
}

function attach(chart: HTMLElement): void {
    const data = JSON.parse(chart.dataset.trend ?? '') as TrendData;
    const count = data.dates.length;
    const plot = chart.querySelector<HTMLElement>('[data-trend-plot]');
    const tip = chart.querySelector<HTMLElement>('[data-trend-tip]');
    if (!plot || !tip || count === 0 || data.lines.length === 0) return;

    const cross = document.createElement('div');
    cross.className = 'pointer-events-none absolute inset-y-0 hidden w-px bg-neutral-500';
    const dots = data.lines.map((line) => {
        const dot = document.createElement('div');
        dot.className = 'pointer-events-none absolute hidden size-2.5 -translate-x-1/2 -translate-y-1/2 rounded-full ring-2 ring-card';
        dot.style.background = line.colour;
        return dot;
    });
    plot.append(cross, ...dots);

    let at: number | null = null;

    const show = (index: number) => {
        at = index;
        const x = xPercent(index, count);
        cross.style.left = `${x}%`;
        cross.classList.remove('hidden');
        data.lines.forEach((line, i) => {
            dots[i].style.left = `${x}%`;
            dots[i].style.top = `${yPercent(stackedTop(data.lines, i, index), data.peak)}%`;
            // An empty layer's dot would cover the dot of the layer below it.
            dots[i].classList.toggle('hidden', !line.values[index]);
        });

        const heading = document.createElement('p');
        heading.className = 'mb-1 font-semibold text-neutral-100';
        heading.textContent = data.dates[index];
        const list = document.createElement('ul');
        list.className = 'flex flex-col gap-0.5';
        // Top layer first, to match the chart.
        for (const line of [...data.lines].reverse()) list.append(row(line.colour, line.name, line.values[index] ?? 0));
        if (data.total) list.append(row(null, 'Total', data.total[index] ?? 0));
        tip.replaceChildren(heading, list);

        // Keep the tooltip inside the chart by putting it on the side with more room.
        tip.style.left = `${x}%`;
        tip.style.transform = x > 50 ? 'translateX(calc(-100% - 0.5rem))' : 'translateX(0.5rem)';
        tip.classList.remove('hidden');
    };

    const hide = () => {
        at = null;
        cross.classList.add('hidden');
        for (const dot of dots) dot.classList.add('hidden');
        tip.classList.add('hidden');
    };

    plot.addEventListener('pointermove', (event) => {
        const box = plot.getBoundingClientRect();
        if (box.width === 0) return;
        const index = nearestIndex((event.clientX - box.left) / box.width, count);
        if (index !== at) show(index);
    });
    plot.addEventListener('pointerleave', () => {
        if (document.activeElement !== plot) hide();
    });
    plot.addEventListener('focus', () => show(at ?? count - 1));
    plot.addEventListener('blur', hide);
    plot.addEventListener('keydown', (event) => {
        const moves: Record<string, number> = {
            ArrowLeft: Math.max(0, (at ?? count - 1) - 1),
            ArrowRight: Math.min(count - 1, (at ?? count - 1) + 1),
            Home: 0,
            End: count - 1,
        };
        if (event.key in moves) {
            event.preventDefault();
            show(moves[event.key]);
        } else if (event.key === 'Escape') {
            hide();
        }
    });
}

if (typeof document !== 'undefined') {
    for (const chart of document.querySelectorAll<HTMLElement>('[data-trend]')) attach(chart);
}

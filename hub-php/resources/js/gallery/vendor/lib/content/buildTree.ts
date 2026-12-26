/** One parent->child edge of the build graph. */
export interface TreeEdge {
  parent: string;
  child: string;
}

/**
 * The build graph of the units reachable from `start`, split into two layers:
 *  - `treeEdges`: a one-parent spanning tree (BFS assigns each unit to its
 *    *shallowest* builder), giving a clean layout backbone.
 *  - `extraEdges`: every other real builder→unit relationship (a unit's other
 *    builders, plus back-edges to ancestors) — the DAG edges the tree omits, so
 *    the graph stays truthful (a con-kbot really does build solar).
 * `order` is the reachable node set in BFS discovery order (root first).
 * Cycle-guarded; self-loops are dropped.
 */
export function buildBuildGraph(
  start: string | undefined,
  edges: Map<string, string[]>,
): { order: string[]; treeEdges: TreeEdge[]; extraEdges: TreeEdge[] } {
  const root = start?.toLowerCase();
  if (!root || !edges.has(root))
    return { order: [], treeEdges: [], extraEdges: [] };
  const seen = new Set<string>([root]);
  const order = [root];
  const treeEdges: TreeEdge[] = [];
  const queue = [root];
  while (queue.length > 0) {
    // biome-ignore lint/style/noNonNullAssertion: queue is non-empty in the loop
    const node = queue.shift()!;
    for (const next of edges.get(node) ?? []) {
      if (!seen.has(next) && edges.has(next)) {
        seen.add(next);
        order.push(next);
        treeEdges.push({ parent: node, child: next });
        queue.push(next);
      }
    }
  }
  // Every reachable builder→unit edge that isn't the tree edge (and isn't a
  // self-loop), deduped — these are drawn faint and revealed on hover.
  const treeKeys = new Set(treeEdges.map((e) => `${e.parent}->${e.child}`));
  const extraKeys = new Set<string>();
  const extraEdges: TreeEdge[] = [];
  for (const node of order) {
    for (const next of edges.get(node) ?? []) {
      if (node === next || !seen.has(next)) continue;
      const key = `${node}->${next}`;
      if (treeKeys.has(key) || extraKeys.has(key)) continue;
      extraKeys.add(key);
      extraEdges.push({ parent: node, child: next });
    }
  }
  return { order, treeEdges, extraEdges };
}

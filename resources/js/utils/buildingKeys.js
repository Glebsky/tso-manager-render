/**
 * Stable, unique v-for keys for building cards.
 *
 * The zone snapshot can contain several entries on one buildingGrid (seen
 * live for mines), so the grid alone is not a key. The identity is
 * grid + uniqueId pair + name; exact duplicates get an ordinal suffix.
 *
 * @param {Array<object>} buildings
 * @returns {string[]} keys in the same order as `buildings`
 */
export function buildingKeys(buildings) {
    const seen = new Map();

    return (buildings || []).map((b) => {
        const base = [
            b?.buildingGrid ?? '-',
            b?.uniqueId1 ?? '-',
            b?.uniqueId2 ?? '-',
            b?.buildingName_string ?? b?.buildingName ?? '',
        ].join(':');
        const n = seen.get(base) ?? 0;
        seen.set(base, n + 1);

        return n === 0 ? base : `${base}#${n}`;
    });
}

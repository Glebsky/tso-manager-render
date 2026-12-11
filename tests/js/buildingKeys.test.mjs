import test from 'node:test';
import assert from 'node:assert/strict';
import { buildingKeys } from '../../resources/js/utils/buildingKeys.js';

// Live case (account MadFX, 2026-12-07): five mines share one buildingGrid,
// and keying cards by grid alone made Vue drop/reuse cards.
test('keys are unique even when buildings share a grid', () => {
    const list = [
        { buildingName_string: 'SalpeterMine', buildingGrid: 7814, uniqueId1: 5, uniqueId2: 9 },
        { buildingName_string: 'SalpeterMine', buildingGrid: 7814, uniqueId1: 5, uniqueId2: 9 },
        { buildingName_string: 'QuestionableLab', buildingGrid: 7233, uniqueId1: 1537365, uniqueId2: 0 },
    ];
    const keys = buildingKeys(list);
    assert.equal(keys.length, 3);
    assert.equal(new Set(keys).size, 3);
});

test('keys are stable for the same building regardless of its position', () => {
    const lab = { buildingName_string: 'QuestionableLab', buildingGrid: 7233, uniqueId1: 1537365, uniqueId2: 0 };
    const other = { buildingName_string: 'Well', buildingGrid: 10, uniqueId1: 1, uniqueId2: 2 };
    assert.equal(buildingKeys([lab, other])[0], buildingKeys([other, lab])[1]);
});

test('missing grid does not collapse cards into one key', () => {
    const keys = buildingKeys([{ buildingName_string: 'A' }, { buildingName_string: 'B' }, { buildingName_string: 'A' }]);
    assert.equal(new Set(keys).size, 3);
});

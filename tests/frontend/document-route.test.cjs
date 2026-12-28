const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const ts = require('typescript');

const source = ts.transpileModule(fs.readFileSync('resources/js/lib/documentRoute.ts', 'utf8'), {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
}).outputText;
const context = { exports: {} };
vm.runInNewContext(source, context);
const { documentRoute } = context.exports;

const pr = {
    status: 'In Progress',
    current_step_id: 11,
    current_office_id: 2,
    current_office_name: 'Barangay Affairs',
    received_at: null,
    workflow_steps: [1, 2, 3, 2].map((office_id, index) => ({
        id: index + 11, step_order: index + 1, office_id,
    })),
};

test('endorsement leaves the sender uncompleted and highlights only the next visit', () => {
    const { steps, summary } = documentRoute(pr);
    assert.equal(summary, 'Step 2 of 4 · Awaiting receipt');
    assert.equal(steps[0].label, 'Endorsed · awaiting receipt at Barangay Affairs');
    assert.equal(steps[0].done, false);
    assert.equal(steps[1].label, 'Awaiting receipt');
    assert.equal(steps[3].label, 'Upcoming office');
    assert.deepEqual(Array.from(steps, step => step.isCurrent), [false, true, false, false]);
});

test('receipt advances the step and marks the sender complete', () => {
    const { steps, summary } = documentRoute({ ...pr, current_step_id: 12, received_at: '2026-12-27T12:00:00Z' });
    assert.equal(summary, 'Step 2 of 4');
    assert.equal(steps[0].done, true);
    assert.equal(steps[1].label, 'Current office');
});

test('a return to the same office highlights its later step', () => {
    const { steps } = documentRoute({ ...pr, current_step_id: 13 });
    assert.equal(steps[1].done, true);
    assert.equal(steps[2].isCurrent, false);
    assert.equal(steps[3].label, 'Awaiting receipt');
    assert.equal(steps[3].isCurrent, true);
});

test('an off-route delivery cannot jump to a matching office further ahead', () => {
    const { steps, summary } = documentRoute({ ...pr, current_office_id: 3, current_office_name: 'Purchasing' });
    assert.equal(summary, 'Awaiting receipt');
    assert.equal(steps.some(step => step.isCurrent), false);
    assert.equal(steps[0].label, 'Endorsed · awaiting receipt at Purchasing');
});

test('a substep handoff stays within its parent until the last child', () => {
    const children = [{ id: 21, step_order: 1, office: { id: 1 } }, { id: 22, step_order: 2, office: { id: 2 } }];
    const workflow_steps = [{ ...pr.workflow_steps[0], substeps: children }, ...pr.workflow_steps.slice(1)];
    const within = documentRoute({ ...pr, workflow_steps, current_substep_id: 21 });
    assert.equal(within.summary, 'Step 1 of 4 · Awaiting receipt');
    assert.equal(within.steps[1].isCurrent, false);
    const next = documentRoute({ ...pr, workflow_steps, current_substep_id: 22 });
    assert.equal(next.summary, 'Step 2 of 4 · Awaiting receipt');
});

test('new and closed documents never show a pending receipt', () => {
    const created = documentRoute({ ...pr, status: 'Created', current_office_id: 1 });
    assert.equal(created.steps[0].label, 'Current office');
    const completed = documentRoute({ ...pr, status: 'Completed' });
    assert.equal(completed.steps.every(step => step.done && !step.isCurrent), true);
    const cancelled = documentRoute({ ...pr, status: 'Cancelled' });
    assert.equal(cancelled.steps.every(step => step.label === 'Route closed' && !step.isCurrent), true);
});

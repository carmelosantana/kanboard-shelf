// The Shelf tools against its page and the task panel. Started by mcp.sh.
import assert from 'node:assert/strict';
import {call, checkTools, denied, seed, web} from './mcp-client.mjs';

const project_id = seed.project;
const read = (as, action, args) => call(as, 'shelf_read', action, {project_id, ...args});
const write = (as, action, args) => call(as, 'shelf_write', action, {project_id, ...args});
const guide = {url: 'https://example.org/Guide?lang=en', title: 'Orchard & garden guide', notes: 'Plan 100%', tags: 'Fruit, soil'};
await checkTools('shelf', 'save', {project_id, ...guide});

const task_id = await call('member', 'create_task', undefined, {project_name: 'Home', title: 'Plan beds'});
assert.ok(task_id > 0, JSON.stringify(task_id));
const saved = await write('member', 'save', {...guide, task_id});
const link_id = saved.item.id;
assert.deepEqual(saved, {created: true, item: {id: link_id, title: guide.title, url: guide.url, notes: guide.notes, tags: ['fruit', 'soil'],
    read: false, tasks: [{id: task_id, title: 'Plan beds'}], revision: 1}});
assert.equal((await write('member', 'save', {...guide, title: 'Again'})).created, false);
for (const filter of [{tag: 'fruit'}, {task_id}, {query: 'GARDEN'}, {state: 'unread'}]) {
    assert.deepEqual((await read('reader', 'list', filter)).items, [saved.item], JSON.stringify(filter));
}
assert.equal((await write('viewer', 'mark_read', {link_id})).item.read, true);
assert.deepEqual((await read('member', 'list', {state: 'read'})).items, []);
const updated = await write('member', 'update', {link_id, revision: 1, notes: 'Read before May'});
assert.deepEqual(updated.item, {...saved.item, notes: 'Read before May', revision: 2});
assert.match((await write('member', 'update', {link_id, revision: 1, title: 'Late'})).error, /changed since that revision/);
console.log('PASS save with a task, find it by tag, task, text and state, mark it read for one person, update it');

const open = await web('member');
const library = () => open({controller: 'ShelfController', action: 'index', plugin: 'Shelf', project_id});
const panel = () => open({controller: 'TaskViewController', action: 'show', project_id, task_id});
for (const page of [await library(), await panel()]) assert.ok(page.includes(guide.title));
assert.ok((await library()).includes('Read before May'));
assert.deepEqual((await write('member', 'detach_task', {link_id, task_id})).item.tasks, []);
assert.ok(!(await panel()).includes(guide.title));
assert.deepEqual((await write('member', 'attach_task', {link_id, task_id})).item.tasks, saved.item.tasks);
assert.ok((await panel()).includes(guide.title));
console.log('PASS the Shelf page and the task panel show the same');

const rules = {save: guide, update: {link_id, revision: 2, title: 'x'}, attach_task: {link_id, task_id}, detach_task: {link_id, task_id}};
const marks = {mark_read: {link_id}, mark_unread: {link_id}};
for (const [action, args] of Object.entries(rules)) assert.deepEqual(await write('viewer', action, args), denied, 'viewer ' + action);
for (const as of ['stranger', 'boss']) {
    for (const [action, args] of Object.entries({...rules, ...marks})) assert.deepEqual(await write(as, action, args), denied, as + ' ' + action);
    for (const [action, args] of Object.entries({list: {}, get: {link_id}})) assert.deepEqual(await read(as, action, args), denied, as + ' ' + action);
}
assert.equal((await write('viewer', 'mark_unread', {link_id})).item.read, false);
assert.deepEqual(await read('member', 'get', {link_id: 99999}), denied);
assert.deepEqual(await write('member', 'save', {...guide, url: 'https://example.org/b', task_id: 99999}), denied);
assert.match((await write('member', 'save', {...guide, url: 'javascript:alert(1)'})).error, /^url: Enter a full address/);
assert.ok((await read('member', 'list', {limit: 51})).error);
assert.deepEqual((await read('member', 'list')).items, [{...updated.item, read: false}]);
console.log('PASS a viewer may only mark links, a stranger and an app admin are denied, bad values change nothing');

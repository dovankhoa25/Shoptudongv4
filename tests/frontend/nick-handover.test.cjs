const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const ts = require('typescript');

// Static markup exercises the real form branches. No Inertia session or network.
process.env.NODE_ENV = 'production';
const { createElement } = require('react');
const { renderToStaticMarkup } = require('react-dom/server');
const source = fs.readFileSync(path.join(__dirname, '../../resources/js/Pages/Admin/NickOrders/HandoverPanel.tsx'), 'utf8');
const output = ts.transpileModule(source, { compilerOptions: {
    jsx: ts.JsxEmit.ReactJSX, module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022, esModuleInterop: true,
} }).outputText;
const context = {
    exports: {}, FormData,
    require: id => ['@inertiajs/react', 'axios'].includes(id) ? {} : require(id),
};
vm.runInNewContext(output, context);
const { default: Panel, HandoverStatus, LoginCheck } = context.exports;
const example = {
    id: 99, status: 'completed', check_status: 'captured', handover_status: 'preparing',
    inventory_review: null, recheck_at: null, can_manage_handover: true,
    nick: { account_name: 'Example', account_password: 'should-not-render' },
};
function render(overrides, component = Panel) {
    const markup = renderToStaticMarkup(createElement(component, { order: { ...example, ...overrides } }));
    assert.doesNotMatch(markup, /should-not-render/);
    return markup;
}

test('sold account check describes a previous capture and makes no claim about the current password', () => {
    assert.match(render({}, LoginCheck), /Đã đăng nhập khi chụp/);
    assert.match(render({ check_status: 'unchecked' }, LoginCheck), /Chưa kiểm tra/);
});

test('ordinary orders, refunds and unauthorized viewers cannot open handover actions', () => {
    assert.equal(render({ handover_status: 'ready' }), '');
    assert.equal(render({ status: 'refunded' }), '');
    assert.equal(render({ can_manage_handover: false }), '');
    assert.equal(render({ status: 'refunded', handover_status: 'waiting_admin' }, HandoverStatus), '');
    const readonly = render({ inventory_review: 'clear', can_manage_handover: false, handover_reason: 'Chờ xác nhận' });
    assert.doesNotMatch(readonly, /password_confirmation|<button/);
});

test('automatic handover describes preparing and verifying without displaying credentials', () => {
    assert.match(render({ auto_handover_phase: 'ready_change' }, HandoverStatus), /Đang chuẩn bị đổi mật khẩu/);
    assert.match(render({ auto_handover_phase: 'verify_change' }, HandoverStatus), /Đang xác minh mật khẩu mới/);
    assert.doesNotMatch(render({ auto_handover_phase: 'verify_change', can_manage_handover: false, handover_reason: 'Đang xác minh' }), /password_confirmation|<button/);
});

test('require a clear inventory review before entering the new password', () => {
    const pending = render({});
    assert.match(pending, /Thần Linh/);
    assert.match(pending, /Hủy Diệt và Thiên Sứ/);
    assert.doesNotMatch(pending, /password_confirmation/);
    const cleared = render({ inventory_review: 'clear' });
    assert.match(cleared, /Bàn giao cho khách/);
    assert.match(cleared, /password_confirmation/);
});

test('the 15-minute hold prevents another review until the recheck time', () => {
    const before = render({ inventory_review: 'flagged', recheck_at: new Date(Date.now() + 900000).toISOString() });
    assert.match(before, /Chờ đủ 15 phút/);
    assert.doesNotMatch(before, /Còn đồ từ 3 sao|password_confirmation/);
    const after = render({ inventory_review: 'flagged', recheck_at: new Date(Date.now() - 60000).toISOString() });
    assert.match(after, /Còn đồ từ 3 sao/);
    assert.doesNotMatch(after, /password_confirmation/);
});

test('an escalated order is actionable but still requires a fresh inventory review', () => {
    assert.match(render({ handover_status: 'waiting_admin' }, HandoverStatus), /Chờ admin xử lý/);
    for (const review of ['still_flagged', 'unknown', 'failed']) {
        const escalated = render({ handover_status: 'waiting_admin', inventory_review: review });
        assert.match(escalated, /Không còn đồ cần giữ/);
        assert.doesNotMatch(escalated, /password_confirmation|Chuyển admin xử lý/);
    }
});

test('the two-file picker is optional, visible only when a review is allowed', () => {
    assert.match(render({}, HandoverStatus), /Chờ kiểm tra kho sau mua/);
    const picker = render({});
    assert.match(picker, /type="file"/);
    assert.match(picker, /multiple=""/);
    assert.match(picker, /accept="\.json"/);
    assert.match(picker, /manifest\.json/);
    assert.match(picker, /snapshot\.json/);
    assert.match(picker, /Hoặc kiểm tra thủ công/);
    assert.doesNotMatch(render({ can_manage_handover: false, handover_reason: 'Chờ kiểm tra' }), /type="file"/);
    assert.doesNotMatch(render({ inventory_review: 'clear' }), /type="file"/);
    assert.doesNotMatch(render({ recheck_at: new Date(Date.now() + 900000).toISOString() }), /type="file"/);
    assert.match(render({ recheck_at: new Date(Date.now() - 1000).toISOString() }), /type="file"/);
});

test('the multipart request contains only the two expected files in either selection order', () => {
    const manifest = new File(['{}'], 'manifest.json');
    const snapshot = new File([new Uint8Array(2 * 1024 * 1024)], 'snapshot.json');
    const body = context.exports.inventoryUpload([snapshot, manifest]);
    assert.ok(body instanceof FormData);
    assert.deepEqual([...body.keys()], ['manifest', 'snapshot']);
    assert.equal(body.get('manifest'), manifest);
    assert.equal(body.get('snapshot'), snapshot);
});

test('reject missing, duplicate, extra, renamed, empty and oversized files before upload', () => {
    const manifest = new File(['{}'], 'manifest.json');
    const snapshot = new File(['{}'], 'snapshot.json');
    const oversized = new Uint8Array(2 * 1024 * 1024 + 1);
    for (const files of [
        [], [manifest], [manifest, manifest], [snapshot, snapshot],
        [manifest, snapshot, new File(['image'], 'image.png')],
        [manifest, new File(['{}'], 'snapshot-old.json')],
        [new File(['{}'], 'Manifest.json'), snapshot],
        [manifest, new File([], 'snapshot.json')],
        [manifest, new File([oversized], 'snapshot.json')],
        [new File([oversized], 'manifest.json'), snapshot],
    ]) assert.throws(() => context.exports.inventoryUpload(files), /tệp/);
});

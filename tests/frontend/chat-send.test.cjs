const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const ts = require('typescript');

// Run the actual composer callbacks with independently controlled HTTP and Echo delivery.
const file = path.resolve(__dirname, '../../resources/js/Features/Chat/ChatWorkspace.tsx');
const source = ts.createSourceFile(file, fs.readFileSync(file, 'utf8'), ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
const names = new Set([
    'CHAT_IMAGE_MAX_COUNT', 'CHAT_SEND_TIMEOUT_MS', 'CHAT_UPLOAD_TIMEOUT_MS',
    'isMessageMine', 'confirmsSend', 'mergeMessages', 'messageAttachments', 'messageReactions', 'errorMessage',
    'finishSend', 'confirmPendingSend', 'handleRealtimeMessage', 'sendMessage', 'sendInternalNote', 'retryFailedMessage',
    'sending', 'sendingInternalNote',
]);
const declarations = [];
function visit(node) {
    if ((ts.isFunctionDeclaration(node) || ts.isVariableDeclaration(node)) && names.delete(node.name?.getText(source))) {
        const name = node.name.getText(source);
        if (ts.isFunctionDeclaration(node)) declarations.push(node.getText(source));
        else if (name === 'sending' || name === 'sendingInternalNote') {
            declarations.push(`Object.defineProperty(globalThis, '${name}', {get: () => ${node.initializer.getText(source)}});`);
        } else {
            const init = node.initializer;
            const body = ts.isCallExpression(init) && init.expression.getText(source) === 'useCallback' ? init.arguments[0] : init;
            declarations.push(`globalThis.${name} = ${body.getText(source)};`);
        }
    }
    ts.forEachChild(node, visit);
}
visit(source);
assert.deepEqual([...names], []);
const script = new vm.Script(ts.transpileModule(declarations.join('\n'), {
    compilerOptions: { target: ts.ScriptTarget.ES2022 },
}).outputText);

function setup() {
    const ref = current => ({ current });
    const agent = { id: 7, username: 'admin' };
    const selected = { id: 15, status: 'waiting_customer', permissions: { reply: true } };
    const requests = [];
    const released = [];
    const context = {
        crypto: require('node:crypto'), FormData, URL: { revokeObjectURL: url => released.push(url) },
        useMemo: fn => fn(), window: { axios: { post(url, data, config) {
            return new Promise((resolve, reject) => requests.push({ url, data, config, resolve, reject }));
        } } },
        selected, selectedRef: ref(selected), selectedIdRef: ref(15), conversationsRef: ref([]),
        composerRef: ref({ get value() { return context.draft; } }),
        mode: 'agent', baseUrl: '/admin/chat', currentUserId: agent.id, props: { auth: { user: agent } },
        draft: '', internalNoteDraft: '', pendingImages: [], publicMessages: [], internalNotes: [], canWriteInternalNote: true,
        messagesRef: ref([]), internalNotesRef: ref([]), optimisticMessageIdRef: ref(-1),
        pendingSendRef: ref(null), pendingNoteRef: ref(null), failedSendsRef: ref(new Map()),
        localImageUrlsRef: ref(new Set()), seenRealtimeMessageIdsRef: ref(new Set()),
        updateConversationFromMessage(message) {
            if (message.id > 0) context.seenRealtimeMessageIdsRef.current.add(message.id);
            context.preview = message;
        },
        commitSelected(value) { context.selectedRef.current = value; }, scheduleMarkRead() {}, setEmojiPickerOpen() {},
    };
    for (const key of ['draft', 'internalNoteDraft', 'pendingImages', 'publicMessages', 'internalNotes', 'error', 'internalNoteError']) {
        const setter = key === 'publicMessages' ? 'setMessages' : 'set' + key[0].toUpperCase() + key.slice(1);
        context[setter] = value => { context[key] = typeof value === 'function' ? value(context[key]) : value; };
    }
    script.runInNewContext(context);
    function saved(index) {
        const { data } = requests[index];
        const internal = !(data instanceof FormData);
        return {
            id: 100 + index, conversation_id: 15, sender: agent, is_internal: internal,
            body: internal ? data.body : data.get('body'),
            client_message_id: internal ? data.client_message_id : data.get('client_message_id'),
            created_at: new Date().toISOString(), seen_by: [], attachments: [], reactions: [],
        };
    }
    return { ui: context, requests, released, saved, echo: message => context.handleRealtimeMessage({ message }) };
}

test('Echo confirms the first send before HTTP, then a late POST cannot unlock or overwrite the next send', async () => {
    const { ui, requests, saved, echo } = setup();
    ui.draft = 'trong nay sẽ nạp em ạ';
    const first = ui.sendMessage();
    ui.draft = '10h có ngay ý';
    assert.equal(ui.sending, true);
    await ui.sendMessage();
    assert.equal(requests.length, 1);
    echo({ ...saved(0), id: 87, conversation_id: 99 });
    echo({ ...saved(0), id: 88, client_message_id: 'another-message' });
    echo({ ...saved(0), id: 89, sender: { id: 9 } });
    assert.equal(ui.sending, true);
    echo(saved(0));
    assert.equal(ui.sending, false);
    assert.equal(ui.draft, '10h có ngay ý');
    const second = ui.sendMessage();
    assert.equal(requests.length, 2);
    requests[0].resolve({ data: { data: saved(0) } });
    await first;
    assert.equal(ui.sending, true);
    assert.equal(ui.preview.body, '10h có ngay ý');
    echo(saved(1));
    ui.draft = 'Tin tiếp theo';
    requests[1].reject(new Error('late network failure'));
    await second;
    assert.equal(ui.sending, false);
    assert.equal(ui.draft, 'Tin tiếp theo');
    assert.equal(ui.error, null);
    assert.equal(ui.failedSendsRef.current.size, 0);
});

test('HTTP alone completes a send, a delayed echo is harmless and identical new text gets a fresh ID', async () => {
    const { ui, requests, saved, echo } = setup();
    ui.draft = 'ok';
    const first = ui.sendMessage();
    requests[0].resolve({ data: { data: saved(0) } });
    await first;
    assert.equal(ui.sending, false);
    ui.draft = 'ok';
    const next = ui.sendMessage();
    echo(saved(0));
    assert.notEqual(saved(0).client_message_id, saved(1).client_message_id);
    assert.equal(ui.preview.client_message_id, saved(1).client_message_id);
    assert.equal(ui.sending, true);
    requests[1].resolve({ data: { data: saved(1) } });
    await next;
    assert.equal(ui.publicMessages.length, 2);
    assert.equal(ui.sending, false);
});

test('a failed upload can be retried with its original ID and releases the preview once on confirmation', async () => {
    const { ui, requests, saved, echo, released } = setup();
    ui.pendingImages = [{ id: 'img', previewUrl: 'blob:1', file: new File(['image'], 'a.png', { type: 'image/png' }) }];
    ui.localImageUrlsRef.current.add('blob:1');
    const first = ui.sendMessage();
    assert.ok(requests[0].config.timeout > 0);
    ui.draft = 'Tin mới không kèm ảnh';
    requests[0].reject(new Error('timeout'));
    await first;
    assert.equal(ui.sending, false);
    assert.equal(ui.publicMessages[0].delivery_state, 'failed');
    assert.equal(ui.pendingImages.length, 0);
    assert.equal(ui.draft, 'Tin mới không kèm ảnh');
    assert.deepEqual(released, []);
    ui.retryFailedMessage(ui.publicMessages[0]);
    assert.equal(saved(0).client_message_id, saved(1).client_message_id);
    echo(saved(1));
    requests[1].config.onUploadProgress({ loaded: 1, total: 1 });
    requests[1].reject(new Error('late'));
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(ui.publicMessages.length, 1);
    assert.equal(ui.publicMessages[0].delivery_progress, undefined);
    assert.equal(ui.draft, 'Tin mới không kèm ảnh');
    assert.equal(ui.sending, false);
    assert.deepEqual(released, ['blob:1']);
});

test('internal notes and public messages have independent confirmations', async () => {
    const { ui, requests, saved, echo } = setup();
    ui.draft = 'Tin';
    const send = ui.sendMessage();
    ui.internalNoteDraft = 'Ghi chú';
    const note = ui.sendInternalNote({ preventDefault() {} });
    assert.equal(ui.sendingInternalNote, true);
    echo(saved(1));
    echo(saved(1));
    assert.equal(ui.selectedRef.current.internal_notes_count, 1);
    assert.equal(ui.sendingInternalNote, false);
    assert.equal(ui.sending, true);
    ui.internalNoteDraft = 'Bản nháp mới';
    requests[1].reject(new Error('late'));
    await note;
    assert.equal(ui.internalNoteDraft, 'Bản nháp mới');
    echo(saved(0));
    requests[0].resolve({ data: { data: saved(0) } });
    await send;
    assert.equal(ui.sending, false);
});

test('switching conversations isolates a late failure from the new composer', async () => {
    const { ui, requests } = setup();
    ui.draft = 'Tin trước';
    const old = ui.sendMessage();
    ui.selectedIdRef.current = 16;
    ui.draft = 'Khách khác';
    requests[0].reject(new Error('timeout'));
    await old;
    assert.equal(ui.error, null);
    assert.equal(ui.draft, 'Khách khác');
    assert.equal(ui.failedSendsRef.current.size, 0);
});

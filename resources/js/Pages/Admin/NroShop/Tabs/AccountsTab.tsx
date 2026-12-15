import { useLiveView } from '@/Realtime/useLiveView';
import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import axios from 'axios';
import { Eye, Plus, MoreVertical, EyeOff, Trash2 } from 'lucide-react';
import { Button, Dropdown, Modal, Form, Input, Select, Space, Table, Tag, Tooltip, message } from 'antd';
import type { NroSnapshot } from '@/Components/Nro/NroSnapshot';
import { base, dateTime, isSold } from '../shared';
import AccountDetailModal from '../Modals/AccountDetailModal';
import PublishModal from '../Modals/PublishModal';
import WarehouseListingsModal from '../Modals/WarehouseListingsModal';
import { DeliverySettingsModal, PasswordModal } from '../Modals/AccountEditModals';
import type { Account, AccountFilters, Capabilities, Inventory, LoginServer, Server } from '../types';

const EMPTY_FILTERS: AccountFilters = {};

export default function AccountsTab({
    accounts,
    pagination,
    initialFilters,
    servers,
    loginServers,
    caps,
    salePolicy,
    shopUrl,
    busy,
    run,
    reload,
    onOpenPolicy,
    dataVersion,
}: {
    accounts: Account[];
    pagination?: { total: number; current: number; pageSize: number };
    initialFilters: AccountFilters;
    servers: Server[];
    loginServers: LoginServer[];
    caps: Capabilities;
    salePolicy: { enabled: boolean; ids: number[] };
    shopUrl: string | null;
    busy: boolean;
    run: (action: () => Promise<unknown>, success?: string) => Promise<void>;
    reload: () => void;
    onOpenPolicy: () => void;
    dataVersion: number;
}) {
    const [filters, setFilters] = useState<AccountFilters>(initialFilters || EMPTY_FILTERS);
    useEffect(() => {
        setFilters(initialFilters || EMPTY_FILTERS);
    }, [initialFilters]);

    const applyFilters = (next: AccountFilters = filters, page = 1) => {
        setFilters(next);
        router.get(
            base,
            { ...next, page },
            {
                preserveState: true,
                preserveScroll: true,
                only: ['accounts', 'accountPagination', 'accountFilters', 'accountStats'],
            },
        );
    };

    // Detail / publish share the loaded account, its snapshot and the item selection.
    const [account, setAccount] = useState<Account | null>(null);
    const [snapshot, setSnapshot] = useState<NroSnapshot | null>(null);
    const [inventory, setInventory] = useState<Inventory[]>([]);
    const [selected, setSelected] = useState<Record<number, number>>({});
    const [detailOpen, setDetailOpen] = useState(false);
    const [publishOpen, setPublishOpen] = useState(false);
    const [detailLoading, setDetailLoading] = useState(false);

    const [warehouse, setWarehouse] = useState<Account | null>(null);
    const [editingPassword, setEditingPassword] = useState<Account | null>(null);
    const [settings, setSettings] = useState<Account | null>(null);

    const [settingsForm] = Form.useForm();
    const [publishForm] = Form.useForm();

    const canPublish = (a: Account) =>
        !isSold(a) &&
        a.status === 'active' &&
        !!a.latest_snapshot_id &&
        caps.manageListings;

    const beginPublish = (a: Account) => {
        publishForm.resetFields();
        setDetailOpen(false);
        setPublishOpen(true);
    };

    const inspect = async (a: Account) => {
        setDetailLoading(true);
        setAccount(null);
        setSnapshot(null);
        setInventory([]);
        setSelected({});
        try {
            const { data } = await axios.get(`${base}/accounts/${a.id}`);
            const fresh = {
                ...a,
                status: data.status,
                latest_snapshot_id: data.latestSnapshotId,
                publishStatus: data.publishStatus,
                publishError: data.publishError,
            };
            setAccount(fresh);
            setSnapshot(data.snapshot);
            setInventory(data.inventory);
            setDetailOpen(true);
        } catch {
            message.error('Không tải được dữ liệu acc');
        } finally {
            setDetailLoading(false);
        }
    };

    useLiveView<any>(account && (detailOpen || publishOpen) ? `${base}/accounts/${account.id}` : null,data=> {
        setAccount(current=>current?{...current,status:data.status,latest_snapshot_id:data.latestSnapshotId,publishStatus:data.publishStatus,publishError:data.publishError}:current);
        setSnapshot(data.snapshot);setInventory(data.inventory);
    });

    const working = busy || detailLoading;

    return (
        <>
            <div className="mb-3 flex flex-wrap gap-2">
                <Input.Search
                    aria-label="Tìm tài khoản"
                    placeholder="Acc, nhân vật, CTV · #id · #tk:acc · #ctv:tên"
                    className="!w-64"
                    value={filters.q || ''}
                    onChange={e => setFilters({ ...filters, q: e.target.value })}
                    onSearch={() => applyFilters()}
                    allowClear
                />
                <Select
                    aria-label="Lọc server"
                    className="min-w-36"
                    placeholder="Tất cả server"
                    allowClear
                    value={filters.server || undefined}
                    onChange={server => setFilters({ ...filters, server })}
                    options={servers.map(v => ({ value: v.id, label: v.name_view || v.name }))}
                />
                <Select
                    aria-label="Lọc trạng thái"
                    className="min-w-40"
                    placeholder="Tất cả trạng thái"
                    allowClear
                    value={filters.state || undefined}
                    onChange={state => setFilters({ ...filters, state })}
                    options={[
                        { value: 'waiting', label: 'Chờ cập nhật kho' },
                        { value: 'hidden', label: 'Kho tạm ẩn khỏi shop' },
                        { value: 'attention', label: 'Cần xử lý' },
                    ]}
                />
                <Button type="primary" onClick={() => applyFilters()}>
                    Lọc
                </Button>
                <Button onClick={() => applyFilters({})}>Xóa lọc</Button>
            </div>

            <Table
                size="small"
                rowKey="id"
                dataSource={accounts}
                scroll={{ x: 1000 }}
                pagination={{
                    current: pagination?.current || 1,
                    total: pagination?.total ?? accounts.length,
                    pageSize: pagination?.pageSize || 30,
                    showSizeChanger: false,
                    showTotal: total => `${total} acc`,
                    onChange: page => applyFilters(filters, page),
                }}
                columns={[
                    {
                        title: 'Acc',
                        dataIndex: 'account_name',
                        width: 200,

                        render: (v, a: Account) => (
                            <>
                                <strong>{v}</strong>
                                <div className="text-xs text-slate-500">
                                    #{a.id} · {a.character_name || 'Chưa quét'}
                                </div>
                            </>
                        ),
                    },
                    { title: 'Người đăng', dataIndex: 'ownerUsername', width: 120, render: v => v || '—' },
                    {
                        title: 'Server',
                        dataIndex: 'server_id',
                        width: 130,
                        render: (v, a: Account) => <><div>{servers.find(s => s.id === v)?.name_view || 'Chưa cấu hình'}</div><div className="text-xs text-slate-500">Đăng nhập: {loginServers.find(s => s.id === a.server_game_id)?.name || 'Chưa cấu hình'}</div></>,
                    },
                    {
                        title: 'Trạng thái kho',
                        dataIndex: 'usage_type',
                        width: 100,
                        render: (v, a: Account) => <><Tag>Kho đồ</Tag>{a.shop_hidden && <Tooltip title="Gói đồ đã ẩn khỏi shop. Đơn đã mua vẫn được giao."><Tag color="orange">Tạm ẩn shop</Tag></Tooltip>}{(a.snapshotFailures ?? 0) >= 3 && <Tag color="red">Dừng tự quét · 3 lần lỗi</Tag>}</>,
                    },
                    {
                        title: 'Tin bán',
                        width: 310,
                        render: (_, a: Account) =>
                            (a.loginSaleBlocked || a.publishStatus === 'login_blocked') ? (
                                <div className="max-w-sm">
                                    <Tag color="red">{a.loginSaleBlocked ? 'Tạm ẩn bán · Cần kiểm tra đăng nhập' : 'Bị chặn đăng nhập'}</Tag>
                                    <p className="mt-1 text-xs text-red-600 dark:text-red-400">
                                        {a.publishError || 'Hãy sửa mật khẩu rồi chạy lại.'}
                                    </p>
                                </div>
                            ) : a.listingCounts ? (
                                <div>
                                    <Button type="link" className="!p-0" onClick={() => setWarehouse(a)}>
                                        {a.listingCounts.active} {a.shop_hidden ? 'gói tạm ẩn' : 'gói đang bán'}
                                    </Button>
                                    <div className="text-xs text-slate-500">
                                        {a.listingCounts.total} gói tổng cộng ·{' '}
                                        {a.listingCounts.total - a.listingCounts.active} gói đã bán / tạm dừng
                                    </div>
                                </div>
                            ) : (
                                <span className="text-slate-500">Không có quyền xem gói đồ</span>
                            ),
                    },
                    {
                        title: 'Dữ liệu game',
                        dataIndex: 'last_synced_at',
                        width: 150,
                        render: (v, a: Account) => <div className="space-y-1 text-xs">
                            <div>{a.flow?.dataLabel || (v ? 'Đã có dữ liệu' : 'Chờ lấy dữ liệu')}</div>
                            {a.flow?.login==='needs_fix' && <Tag color="red">Cần sửa đăng nhập</Tag>}
                            <div className={a.flow?.online ? 'text-sky-600' : 'text-slate-500'}>{a.flow?.activityLabel || 'Bot offline'}</div>
                            <div className="text-slate-500">{v ? dateTime(v) : 'Chưa cập nhật'}</div>
                        </div>,
                    },
                    {
                        title: 'Thao tác',
                        width: 130,
                        render: (_, a: Account) => (
                            <Space wrap>
                                {(caps.readAccountSnapshots || caps.manageListings) && (
                                    <Tooltip title="Xem dữ liệu"><Button aria-label="Xem dữ liệu" icon={<Eye size={16} />} disabled={working} onClick={() => inspect(a)} /></Tooltip>
                                )}
                                {canPublish(a) && (
                                    <Tooltip title="Tạo gói đồ">
                                        <Button type="primary" aria-label="Tạo gói đồ" icon={<Plus size={16} />}
                                            disabled={working} onClick={() => inspect(a)} />
                                    </Tooltip>
                                )}
                                {(caps.manageAccounts || caps.settings) && (
                                    <Dropdown
                                        trigger={['click']}
                                        menu={{
                                            items: [
                                                ...(caps.manageAccounts
                                                    ? [
                                                          ...(a.usage_type === 'warehouse' ? [{
                                                              key: 'visibility',
                                                              icon: a.shop_hidden ? <Eye size={14} /> : <EyeOff size={14} />,
                                                              label: a.shop_hidden ? 'Hiện lại gói đồ trên shop' : 'Tạm ẩn acc và gói đồ khỏi shop',
                                                              disabled: working,
                                                              onClick: () => run(() => axios.patch(`${base}/accounts/${a.id}/visibility`, { hidden: !a.shop_hidden }),
                                                                  a.shop_hidden ? 'Đã hiện lại gói đồ đang bán' : 'Đã ẩn khỏi shop. Đơn đã mua vẫn được giao.'),
                                                          }] : []),
                                                          {
                                                              key: 'scan',
                                                              label: 'Lấy dữ liệu',
                                                              disabled: working || isSold(a) || a.status !== 'active',
                                                              onClick: () =>
                                                                  run(
                                                                      () => axios.post(`${base}/accounts/${a.id}/scan`),
                                                                      'Đã xếp hàng lấy dữ liệu',
                                                                  ),
                                                          },
                                                          {
                                                              key: 'remove', icon: <Trash2 size={14} />, danger: true,
                                                              label: 'Xóa tài khoản khỏi kho', disabled: working,
                                                              onClick: () => Modal.confirm({
                                                                  title: `Xóa acc #${a.id} khỏi kho?`,
                                                                  content: <div className="space-y-2"><strong className="break-all">{a.account_name}</strong><p>Tin chưa bán sẽ được thu hồi, yêu cầu quét đang chờ sẽ bị hủy. Lịch sử giao dịch được giữ lại.</p><p>Không thể xóa khi còn đơn chưa giao hoặc tool đang xử lý.</p></div>,
                                                                  okText: 'Xóa khỏi kho', cancelText: 'Giữ lại', okButtonProps: { danger: true },
                                                                  onOk: async () => {
                                                                      try {
                                                                          await axios.delete(`${base}/accounts/${a.id}`);
                                                                          message.success('Đã xóa tài khoản khỏi kho');
                                                                          window.dispatchEvent(new Event('admin:refresh-if-offline'));
                                                                      } catch (e) {
                                                                          message.error(axios.isAxiosError(e) ? e.response?.data?.message || 'Không xóa được tài khoản' : 'Không xóa được tài khoản');
                                                                          throw e;
                                                                      }
                                                                  },
                                                              }),
                                                          },
                                                          {
                                                              key: 'password',
                                                              label: 'Sửa mật khẩu',
                                                              disabled: isSold(a) || a.status !== 'active',
                                                              onClick: () => setEditingPassword(a),
                                                          },
                                                      ]
                                                    : []),
                                                ...(caps.settings
                                                    ? [
                                                          {
                                                              key: 'settings',
                                                              label: 'Cấu hình giao đồ',
                                                              disabled: isSold(a),
                                                              onClick: () => {
                                                                  setSettings(a);
                                                                  settingsForm.setFieldsValue(a);
                                                              },
                                                          },
                                                      ]
                                                    : []),
                                            ],
                                        }}
                                    >
                                        <Button aria-label="Thao tác khác" title="Thao tác khác" icon={<MoreVertical size={16} />} disabled={working} />
                                    </Dropdown>
                                )}
                            </Space>
                        ),
                    },
                ]}
            />

            <AccountDetailModal
                open={detailOpen}
                account={account}
                snapshot={snapshot}
                inventory={inventory}
                selected={selected}
                setSelected={setSelected}
                servers={servers}
                caps={caps}
                salePolicy={salePolicy}
                busy={working}
                canPublish={canPublish}
                onClose={() => {
                    setDetailOpen(false);
                    setAccount(null);
                }}
                onReload={a => inspect(a)}
                onPublish={beginPublish}
                onOpenPolicy={onOpenPolicy}
                run={run}
            />

            <PublishModal
                open={publishOpen}
                account={account}
                selected={selected}
                inventory={inventory}
                form={publishForm}
                servers={servers}
                busy={working}
                onBack={() => {
                    setPublishOpen(false);
                    setDetailOpen(!!account);
                }}
                onDone={() => {
                    setPublishOpen(false);
                    setDetailOpen(false);
                    setAccount(null);
                    reload();
                }}
                run={run}
            />

            <WarehouseListingsModal
                account={warehouse}
                caps={caps}
                shopUrl={shopUrl}
                busy={working}
                onClose={() => setWarehouse(null)}
                run={run}
            />

            <PasswordModal
                account={editingPassword}
                busy={working}
                onClose={() => setEditingPassword(null)}
                run={run}
            />

            <DeliverySettingsModal
                account={settings}
                form={settingsForm}
                servers={servers}
                loginServers={loginServers}
                busy={working}
                onClose={() => setSettings(null)}
                run={run}
            />
        </>
    );
}

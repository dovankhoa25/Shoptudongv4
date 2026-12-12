import { Alert, Modal, Form, Input, Select, Switch, InputNumber, Tabs } from "antd";
import { useForm } from "@inertiajs/react";
import { ICategory } from "@/InterFaces/category";
import { IGameType } from "@/InterFaces/gametype";
import { useToast } from "@/Components/ToastProvider";
import { useState, useEffect } from "react";
import { FolderOpen, Gamepad2, Image as ImageIcon, Upload as UploadIcon } from "lucide-react";
import { CustomUpload } from "@/Components/Upload/CustomUpload";
import axios from "axios";
import { accountAutoBase, captureLabels, type AutoConfig } from '../Nicks/components/AutoAccountPublish';

interface IProps {
    onClose: () => void;
    category?: ICategory | null;
}

export default function CategoryModal({ onClose, category }: IProps) {
    const [gameTypes, setGameTypes] = useState<IGameType[]>([]);
    const [loadingGameTypes, setLoadingGameTypes] = useState(false);
    const [imageType, setImageType] = useState<'url' | 'file'>('file');
    const [autoConfig, setAutoConfig] = useState<AutoConfig | null>(null);
    const [autoConfigError, setAutoConfigError] = useState(false);

    const { data, setData, post, processing, reset, transform } = useForm({
        game_type_id: category?.game_type_id || null,
        name: category?.name || "",
        image_url: category?.image_url || "",
        image_file: null as File | null,
        template: category?.template || "default",
        is_public: category?.is_public ?? true,
        status: category?.status || "active",
        sort_order: category?.sort_order || 0,
        auto_capture_type: category?.auto_capture_type || null,
        auto_server_game_id: category?.auto_server_game_id || null,
        auto_server_id: category?.auto_server_id || null,
        auto_server_index: category?.auto_server_index || 1,
    });

    const toast = useToast();

    useEffect(() => {
        const controller = new AbortController();
        axios.get(`${accountAutoBase}/config`, { signal: controller.signal })
            .then(response => {
                const config = response.data.data;
                if (!Array.isArray(config?.loginServers) || !Array.isArray(config?.servers)) throw new Error('Unexpected server config response');
                setAutoConfig(config);
            })
            .catch(error => { if (!axios.isCancel(error)) setAutoConfigError(true); });
        return () => controller.abort();
    }, []);

    // Load game types when component mounts
    useEffect(() => {
        const fetchGameTypes = async () => {
            setLoadingGameTypes(true);
            try {
                const response = await axios.get('/admin/games/categories-game-types');
                setGameTypes(response.data.data || response.data);
            } catch (error) {
                console.error('Error fetching game types:', error);
                toast.error('Không thể tải danh sách loại game!');
            } finally {
                setLoadingGameTypes(false);
            }
        };

        fetchGameTypes();
    }, []);

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();

        // Validate form
        if (!data.name.trim()) {
            toast.error('Vui lòng nhập tên danh mục!');
            return;
        }

        if (!data.game_type_id) {
            toast.error('Vui lòng chọn loại game!');
            return;
        }
        if (data.auto_capture_type && (!data.auto_server_game_id || !data.auto_server_id)) {
            toast.error('Chọn server đăng nhập và server hiển thị cho danh mục đăng tự động.');
            return;
        }

        // Prepare data for submission
        const submitData = new FormData();
        submitData.append('game_type_id', data.game_type_id.toString());
        submitData.append('name', data.name);
        submitData.append('template', data.template);
        submitData.append('is_public', data.is_public ? '1' : '0');
        submitData.append('status', data.status);
        submitData.append('sort_order', data.sort_order.toString());
        submitData.append('auto_capture_type', data.auto_capture_type || '');
        submitData.append('auto_server_game_id', data.auto_server_game_id?.toString() || '');
        submitData.append('auto_server_id', data.auto_server_id?.toString() || '');
        submitData.append('auto_server_index', data.auto_server_index.toString());

        // Handle image based on type
        if (imageType === 'file' && data.image_file) {
            submitData.append('image', data.image_file);
        } else if (imageType === 'url' && data.image_url.trim()) {
            submitData.append('image_url', data.image_url);
        }

        // Add method for PUT requests
        // if (category?.id) {
        //     submitData.append('_method', 'PUT');
        // }

        const submitOptions = {
            onSuccess: () => {
                toast.success(`Danh mục "${data.name}" đã được ${category?.id ? 'cập nhật' : 'tạo'} thành công!`);
                onClose();
                if (!category?.id) reset();
            },
            onError: (errors: any) => {
                console.error('Submit errors:', errors);
                toast.error(`${category?.id ? 'Cập nhật' : 'Tạo'} danh mục thất bại. Vui lòng thử lại!`);
            }
        };

        // useForm submits its own state unless transformed. Use the prepared
        // multipart payload so images and nullable auto settings match PHP fields.
        transform(() => submitData);
        if (category?.id) {
            post(`/admin/games/categories/${category.id}?_method=PUT`, submitOptions);
        } else {
            post("/admin/games/categories", submitOptions);
        }
    };

    const handleNameChange = (e: React.ChangeEvent<HTMLInputElement>) => {
        const name = e.target.value;
        setData("name", name);
    };

    const templateOptions = [
        { label: '🎮 Mặc định', value: 'default' },
        { label: '📱 Vòng Quay', value: 'spin' },
        { label: '🖥️ Random', value: 'random' },
        { label: '🎯 Dịch Vụ', value: 'service' },
        // { label: '🎲 Casino', value: 'casino' },
        // { label: '⚽ Sports', value: 'sports' },
    ];

    const statusOptions = [
        { label: '✅ Hoạt động', value: 'active' },
        { label: '⏸️ Tạm dừng', value: 'inactive' },
        { label: '🚧 Bảo trì', value: 'maintenance' },
    ];

    return (
        <Modal
            open
            onCancel={onClose}
            onOk={handleSubmit}
            okText={category?.id ? "Cập nhật" : "Tạo mới"}
            cancelText="Hủy"
            centered
            className="custom-modal rounded-xl overflow-hidden"
            title={
                <div className="flex items-center gap-3 text-lg font-semibold text-gray-800 bg-gradient-to-r from-blue-50 to-purple-50 -mx-6 -mt-4 px-6 py-4 border-b border-gray-100">
                    <div className="w-8 h-8 bg-gradient-to-br from-blue-500 to-purple-600 rounded-lg flex items-center justify-center">
                        <FolderOpen className="w-4 h-4 text-white" />
                    </div>
                    {category?.id ? "Chỉnh sửa danh mục" : "Tạo danh mục mới"}
                </div>
            }
            confirmLoading={processing}
            width={850}
        >
            <Form className="space-y-6" layout="vertical" initialValues={data}>
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    {/* Game Type Selection */}
                    <Form.Item
                        label={<div className="font-semibold text-gray-700 text-sm">Loại game</div>}
                        name="game_type_id"
                        rules={[{ required: true, message: "Vui lòng chọn loại game!" }]}
                        className="col-span-2"
                    >
                        <Select
                            placeholder="Chọn loại game..."
                            value={data.game_type_id}
                            onChange={(value) => setData("game_type_id", value)}
                            loading={loadingGameTypes}
                            size="large"
                            showSearch
                            optionFilterProp="children"
                            filterOption={(input, option) =>
                                (option?.searchText ?? '').toLowerCase().includes(input.toLowerCase())
                            }
                            className="rounded-xl"
                            style={{ borderRadius: '12px' }}
                            options={gameTypes.map(gameType => ({
                                label: (
                                    <div className="flex items-center gap-2 py-1">
                                        <Gamepad2 className="w-4 h-4 text-blue-500" />
                                        <span className="font-medium">{gameType.name}</span>
                                    </div>
                                ),
                                value: gameType.id,
                                searchText: gameType.name // Add this for filtering
                            }))}
                        />
                    </Form.Item>

                    {/* Category Name */}
                    <Form.Item
                        label={<div className="font-semibold text-gray-700 text-sm">Tên danh mục</div>}
                        name="name"
                        rules={[
                            { required: true, message: "Vui lòng nhập tên danh mục!" },
                            { min: 2, message: "Tên danh mục phải có ít nhất 2 ký tự!" },
                            { max: 100, message: "Tên danh mục không được vượt quá 100 ký tự!" }
                        ]}
                    >
                        <Input
                            placeholder="Nhập tên danh mục..."
                            value={data.name}
                            onChange={handleNameChange}
                            size="large"
                            className="rounded-xl border-gray-200 hover:border-blue-400 focus:border-blue-500 transition-colors"
                            prefix={<FolderOpen className="w-4 h-4 text-gray-400" />}
                        />
                    </Form.Item>

                    {/* Template */}
                    <Form.Item
                        label={<div className="font-semibold text-gray-700 text-sm">Template</div>}
                        name="template"
                    >
                        <Select
                            placeholder="Chọn template hiển thị..."
                            value={data.template}
                            onChange={(value) => setData("template", value)}
                            options={templateOptions}
                            size="large"
                            className="rounded-xl"
                            style={{ borderRadius: '12px' }}
                        />
                    </Form.Item>

                    {/* Status */}
                    <Form.Item
                        label={<div className="font-semibold text-gray-700 text-sm">Trạng thái</div>}
                        name="status"
                    >
                        <Select
                            placeholder="Chọn trạng thái..."
                            value={data.status}
                            onChange={(value) => setData("status", value)}
                            options={statusOptions}
                            size="large"
                            className="rounded-xl"
                            style={{ borderRadius: '12px' }}
                        />
                    </Form.Item>

                    {/* Sort Order */}
                    <Form.Item
                        label={<div className="font-semibold text-gray-700 text-sm">Thứ tự sắp xếp</div>}
                        name="sort_order"
                        rules={[{ type: 'number', min: 0, message: "Thứ tự phải là số không âm!" }]}
                    >
                        <InputNumber
                            className="w-full rounded-xl border-gray-200 hover:border-blue-400 focus:border-blue-500"
                            placeholder="Nhập số thứ tự..."
                            value={data.sort_order}
                            onChange={(value) => setData("sort_order", value || 0)}
                            min={0}
                            max={9999}
                            size="large"
                            controls={{
                                upIcon: <span className="text-blue-500">+</span>,
                                downIcon: <span className="text-blue-500">-</span>
                            }}
                        />
                    </Form.Item>

                    {/* Is Public Switch */}
                    <Form.Item
                        label={<div className="font-semibold text-gray-700 text-sm">Hiển thị công khai</div>}
                        name="is_public"
                        valuePropName="checked"
                    >
                        <div className="flex items-center gap-3 bg-gray-50 p-3 rounded-xl">
                            <Switch
                                checked={data.is_public}
                                onChange={(checked: boolean) => setData("is_public", checked)}
                                checkedChildren="Công khai"
                                unCheckedChildren="Riêng tư"
                                className="shadow-sm"
                                style={{
                                    backgroundColor: data.is_public ? '#3b82f6' : '#d1d5db'
                                }}
                            />
                            <span className="text-sm text-gray-600">
                                {data.is_public ? '🌐 Danh mục sẽ hiển thị công khai' : '🔒 Chỉ admin mới thấy được'}
                            </span>
                        </div>
                    </Form.Item>
                </div>

                {data.template === 'default' && <div className="rounded-xl border border-gray-200 p-4 dark:border-gray-700">
                    <h3 className="mb-2 font-semibold">Đăng acc tự động bằng QLTK</h3>
                    <p className="mb-4 text-sm text-gray-500">Mỗi danh mục dùng một kiểu chụp và server mặc định. Người đăng chỉ cần nhập tài khoản, mật khẩu, giá, mô tả và danh mục.</p>
                    {autoConfigError && <Alert className="mb-4" type="warning" showIcon message="Chưa tải được cấu hình server. Đóng và mở lại để thử lại; các giá trị đã lưu vẫn được giữ." />}
                    <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2">
                        <Form.Item label="Kiểu chụp tự động">
                            <Select allowClear placeholder="Không dùng đăng tự động" value={data.auto_capture_type}
                                onChange={value => setData('auto_capture_type', value || null)}
                                options={Object.entries(captureLabels).map(([value, label]) => ({ value, label }))} />
                        </Form.Item>
                        <Form.Item label="Server đăng nhập game">
                            <Select allowClear showSearch optionFilterProp="label" value={data.auto_server_game_id} disabled={!autoConfig}
                                onChange={value => setData('auto_server_game_id', value || null)}
                                placeholder="Lấy IP/port từ bảng server đăng nhập"
                                options={autoConfig?.loginServers.map(server => ({ value: server.id, label: `${server.name} (${server.ip}:${server.port})` })) || []} />
                        </Form.Item>
                        <Form.Item label="Server hiển thị trên tin bán">
                            <Select allowClear showSearch optionFilterProp="label" value={data.auto_server_id} disabled={!autoConfig}
                                onChange={value => setData('auto_server_id', value || null)} placeholder="Chọn server"
                                options={autoConfig?.servers.map(server => ({ value: server.id, label: server.name_view || server.name })) || []} />
                        </Form.Item>
                        <Form.Item label="Thứ tự server trong client 250" help="Ví dụ SV2 chọn 2; không dùng ID của bảng server làm thứ tự.">
                            <InputNumber className="w-full" min={1} max={20} precision={0} value={data.auto_server_index}
                                onChange={value => setData('auto_server_index', value || 1)} />
                        </Form.Item>
                    </div>
                </div>}

                {/* Image Section with Tabs */}
                <Form.Item
                    label={<div className="font-semibold text-gray-700 text-sm">Ảnh đại diện</div>}
                >
                    <div className="border border-gray-200 rounded-xl p-4 bg-gray-50">
                        <Tabs
                            activeKey={imageType}
                            onChange={(key) => setImageType(key as 'url' | 'file')}
                            size="small"
                            className="mb-4"
                            items={[

                                {
                                    key: 'file',
                                    label: (
                                        <span className="flex items-center gap-2">
                                            <UploadIcon className="w-4 h-4" />
                                            Upload file
                                        </span>
                                    ),
                                    children: (
                                        <div className="space-y-3">
                                            <CustomUpload
                                                value={data.image_file}
                                                onChange={(file) => setData("image_file", file)}
                                                maxSize={2}
                                            />
                                            <div className="text-xs text-gray-500">
                                                Hỗ trợ: JPG, PNG, GIF, WebP. Kích thước tối đa: 2MB
                                            </div>
                                        </div>
                                    )
                                }
                            ]}
                        />

                        {/* Preview Section */}
                        {(data.image_file || data.image_url) && (
                            <div className="mt-4 p-3 bg-white rounded-lg border border-gray-200">
                                <p className="text-sm font-medium text-gray-700 mb-2">Preview:</p>
                                <div className="w-24 h-24 rounded-lg overflow-hidden border border-gray-200 bg-gray-100">
                                    {!data.image_file && data.image_url ? (
                                        <img
                                            src={data.image_url}
                                            alt="Preview"
                                            className="w-full h-full object-cover"
                                            onError={(e) => {
                                                e.currentTarget.style.display = 'none';
                                                e.currentTarget.parentElement!.innerHTML = `
                                                    <div class="w-full h-full bg-red-50 border border-red-200 rounded-lg flex items-center justify-center">
                                                        <span class="text-red-400 text-xs">Lỗi ảnh</span>
                                                    </div>
                                                `;
                                            }}
                                        />
                                    ) : imageType === 'file' && data.image_file ? (
                                        <img
                                            src={URL.createObjectURL(data.image_file)}
                                            alt="Preview"
                                            className="w-full h-full object-cover"
                                        />
                                    ) : null}
                                </div>
                            </div>
                        )}
                    </div>
                </Form.Item>

                <div className="bg-gradient-to-r from-blue-50 to-purple-50 p-4 rounded-xl border border-blue-100">
                    <p className="font-semibold text-gray-800 text-sm mb-2">💡 Lưu ý quan trọng:</p>
                    <ul className="text-sm text-gray-600 space-y-1">
                        <li className="flex items-start gap-2">
                            <span className="text-blue-500 mt-0.5">•</span>
                            <span>Template quyết định cách hiển thị danh mục trên frontend</span>
                        </li>
                        <li className="flex items-start gap-2">
                            <span className="text-blue-500 mt-0.5">•</span>
                            <span>Thứ tự sắp xếp: số nhỏ hơn sẽ hiển thị trước</span>
                        </li>
                        <li className="flex items-start gap-2">
                            <span className="text-blue-500 mt-0.5">•</span>
                            <span>Chọn ảnh từ thiết bị. Nếu không chọn ảnh mới, ảnh đang dùng được giữ nguyên.</span>
                        </li>
                        <li className="flex items-start gap-2">
                            <span className="text-blue-500 mt-0.5">•</span>
                            <span>Danh mục riêng tư chỉ admin mới thấy được</span>
                        </li>
                    </ul>
                </div>
            </Form>
        </Modal>
    );
}

# Số liệu danh mục công khai

API `GET /api/game-types-with-categories` giữ nguyên hai trường số liệu:

| Template | `serverCount` | `historyCount` |
| --- | --- | --- |
| `default` (bao gồm template `null`) | Nick có trạng thái `not_sold` | Nick có trạng thái `sold` |
| `service` | Đơn `pending` hoặc `approved` | Đơn `completed` |

Danh mục chưa có dữ liệu trả số nguyên `0`. Đơn dịch vụ `rejected` không được đếm.
Các template khác giữ hành vi trước đây.

Mỗi lần dựng cache chỉ có một truy vấn thống kê nick theo `category_id` và một
truy vấn thống kê đơn dịch vụ qua `category_service`, không truy vấn riêng từng
danh mục. Bỏ qua truy vấn thống kê nếu không có template tương ứng. Khi có cả
hai loại, phần dựng danh mục dùng tổng cộng 5 truy vấn (game, danh mục, ảnh,
thống kê nick, thống kê dịch vụ). Không đọc thông tin tài khoản hay mật khẩu để đếm.

Đơn dịch vụ chỉ lưu `service_id`, nên số liệu được tính theo danh mục đang gán
dịch vụ ở thời điểm dựng cache. Nếu một dịch vụ thuộc nhiều danh mục, đơn của
dịch vụ đó được tính trong mỗi danh mục tương ứng; số liệu không thể hiện danh
mục gốc lúc khách đặt đơn.

Giữ TTL backend 300 giây và TTL trang chủ Next.js 600 giây. Thay đổi nick hoặc
trạng thái đơn không bổ sung thao tác xóa cache danh mục; số mới xuất hiện khi
cache được dựng lại theo cơ chế hiện tại. Khóa payload chuyển sang `v3` để không
đọc lại dữ liệu random từ cache phiên bản cũ.

Hai frontend 123nick và shophhp hiển thị dịch vụ là “Đang xử lý” / “Hoàn thành”,
và dùng `0` khi thiếu số liệu default hoặc service.

Khi triển khai backend, áp dụng migration bổ sung index `(service_id, status)`:

```sh
php artisan migrate --path=database/migrations/2026_12_17_000003_add_service_order_catalog_count_index.php --force
```

Index đọc `(category_id, status, price, id)` của nick đã có từ migration
`2026_09_15_000002_add_catalog_and_dashboard_read_indexes.php`.

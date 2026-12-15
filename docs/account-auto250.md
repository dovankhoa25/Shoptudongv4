# Đăng acc tự động bằng QLTK DragonBoy 250

Luồng này tạo hàng đợi riêng `account_auto_jobs`, không giao acc cho worker bán đồ hoặc quét kho cũ. Tin bán chỉ được tạo sau khi tool gửi đủ bộ ảnh gốc và backend chấp nhận kết quả. Mật khẩu được mã hóa bằng cơ chế NRO hiện có; không xuất mật khẩu trong danh sách admin hoặc nhật ký tiến trình.

Tin tự động và tin thủ công đều được lưu trong `nicks`; ảnh bán đều thuộc `Nick`, bảng `media`, collection `images`, cùng cách đặt ảnh đại diện và thứ tự gallery. Cả hai dùng chung `NickListingService` để tạo tin và lưu ảnh. Không tạo bảng ảnh tự động riêng.

Trong khi tool đang tải, ảnh cũng được lưu bằng hệ thống Media hiện có, nhưng thuộc `AccountAutoJob`, collection `capture-images`, trên disk riêng `nick-staging`. Khi xác nhận đủ ảnh, hệ thống sao chép nguyên ảnh vào gallery của Nick theo luồng chung. Bản tải tạm giữ riêng để đối chiếu kết quả hoặc gửi lại; không nằm trong danh sách ảnh bán. `account_auto_jobs` chỉ quản lý chụp, lỗi và đăng lại, không phải kho tài khoản bán thứ hai.

## Triển khai backend và admin

1. Sao lưu cơ sở dữ liệu theo quy trình triển khai hiện có.
2. Triển khai PHP, routes, bootstrap và frontend admin cùng phiên bản. Build admin với `npm run build` và tải đủ thư mục asset theo manifest.
3. Chạy migration riêng của tính năng:

```sh
php artisan migrate --path=database/migrations/2026_12_11_000001_create_account_auto_jobs.php --force
php artisan migrate --path=database/migrations/2026_12_11_000002_add_account_auto_capture_guards.php --force
```

4. Dùng nguyên các giá trị HMAC vàng/ngọc hiện có: `NRO_TRADING_V3_ENABLED=true`, `NRO_TRADING_V3_TOOL_ID`, `NRO_TRADING_V3_HMAC_SECRET`. Không đổi key của tool vàng/ngọc đang chạy. Key cần ít nhất 32 ký tự. Làm mới config/route cache theo quy trình triển khai; không ghi key vào JavaScript, source hoặc ảnh.
5. Cho phép request tối đa 32 MiB ở reverse proxy và PHP (`client_max_body_size 32m`, `post_max_size=32M`). Giới hạn áp dụng cho cả nội dung và thông tin bộ ảnh. Mỗi ảnh PNG tối đa 20 MiB và 40 triệu pixel, mỗi cạnh tối đa 16384 pixel. Mỗi bộ tối đa 200 ảnh. `upload_max_filesize` không quyết định dung lượng gửi theo giao thức này.
6. Đảm bảo disk `nick-staging` là kho riêng và disk media hiện có ghi được. Không công khai thư mục staging.
7. Trong sửa danh mục, cấu hình kiểu chụp, server đăng nhập (`server_game_login`), server dùng để hiển thị thuộc tính (`servers`), và số server trong client 250 (1–20). Host/port lấy từ bảng server đăng nhập, không lấy từ file server mặc định của tool. Danh mục chưa cấu hình hoặc server bị ẩn sẽ không nhận yêu cầu tự động. Không cần sửa bảng login legacy để thêm primary key; migration mới sử dụng integer index phù hợp schema cũ.

## Sử dụng

Tại `/admin/games/accounts/create`, chọn đăng tự động. Chỉ nhập tài khoản, mật khẩu, giá, mô tả (được để trống) và danh mục. Checkbox rương tương lai áp dụng cho tầm trung; tool chỉ đi khi task từ #25 trở lên.

QLTK nhập API gốc `https://api.shophhp.net/app/v3/`, tool ID/key HMAC đang dùng và danh sách proxy. Worker tự nối đường dẫn `account-auto/`; không điền phần này hai lần. Tool thử từng proxy cho việc đăng nhập game, rồi IP máy. Thất bại toàn bộ sẽ gửi `network_exhausted` để chuyển sang `waiting_retry`; không tự xếp hàng lặp vô hạn. Admin sửa thông tin nếu cần rồi bấm đăng lại.

Trạng thái admin: `queued`, `processing`, `published`, `waiting_retry`, `rejected`, `failed`. Sai mật khẩu và chưa tạo nhân vật là `rejected`, không tạo `Nick` công khai. Dữ liệu này vẫn được giữ riêng cho admin sửa/đăng lại. Bộ ảnh không có món phù hợp (`listingReady=false`) cũng không được đăng.

Tool giữ journal cục bộ cho kết quả chưa được API xác nhận. Khi lỗi upload/HTTP sau khi chụp, gửi lại đúng ảnh và kết quả; không cần đăng nhập/chụp lại. Thứ tự `manifest.uploadImages` quyết định thứ tự trên tin bán. Ảnh đầu tiên luôn là ảnh đại diện, bất kể tên tệp, thuộc tính `role` hay thứ tự truyền. Không quét tất cả PNG trong thư mục để đăng.

## API và xử lý trùng

Các endpoint HMAC dưới `/app/v3/account-auto/` gồm `POST claim`, `POST jobs/{id}/heartbeat`, `POST jobs/{id}/images`, `POST jobs/{id}/images/batch`, `POST jobs/{id}/complete` và `GET jobs/{id}/receipt`. Chữ ký `TradingHmac` dùng toàn bộ nội dung request, bao gồm từng byte ảnh.

### Gửi bộ ảnh trong một request

Cập nhật backend và làm mới cache route trước khi nâng cấp tool. Phiên bản hỗ trợ tải theo lô trả `data.imageBatchVersion=1` và `data.imageBatchMaxBytes` khi đọc receipt. Giới hạn là mức nhỏ hơn giữa 32 MiB và `post_max_size` nếu PHP có giới hạn. Tool cũ tiếp tục dùng `/images` dạng JSON/base64. Không cần migration mới cho tính năng này.

`POST jobs/{id}/images/batch` dùng `application/octet-stream`. Bốn byte đầu là số nguyên không dấu big-endian ghi độ dài JSON UTF-8, tối đa 512 KiB. Sau JSON là dữ liệu PNG nối theo đúng thứ tự của danh sách `images` trong request. JSON gồm `leaseToken`, `workerInstance` và `images`. Mỗi phần tử chứa `index` (vị trí trên tin từ 0), `name`, `sha256` và `bytes`. Phản hồi `data.images` trả các cặp `index` và `id`. Nếu gặp HTTP 413, chia bộ ảnh thành các lô nhỏ hơn, giữ nguyên chỉ số từng ảnh. Dùng các ID theo thứ tự vị trí khi gọi `/complete`. Không đăng tin khi thiếu ảnh.

Lease hiện tại 3 phút; heartbeat mặc định mỗi 20 giây. Khi hết lease, yêu cầu chuyển sang chờ admin đăng lại. Tool không được hoàn thành/renew lượt cũ sau khi admin đã tạo lượt mới. Claim lặp cùng worker khi lease còn hiệu lực trả lại đúng job/token cũ để phục hồi response bị mất. Upload lặp cùng index/hash trả cùng ID. Complete lặp cùng payload trả cùng Nick; payload khác hoặc token cũ bị từ chối. Hết lease và trạng thái terminal vẫn có thể đọc receipt bằng worker/token tương ứng. Không đăng lại một job đã published.

Mỗi job dùng một `workerInstance` UUID ổn định riêng, lưu journal trước khi gửi claim để lấy lại kết quả nếu mất response. Khóa `claim_key` UNIQUE giữ mỗi UUID ở một job đang xử lý. Khóa `capture_key` UNIQUE chặn chụp đồng thời cùng tài khoản tại cùng host/port trên toàn hệ thống, kể cả khác người đăng, danh mục hoặc dòng cấu hình server trùng nhau. Tài khoản và host được so sánh không phân biệt chữ hoa; host bỏ dấu chấm cuối. Mỗi candidate được khóa riêng; acc bị chặn không ngăn acc khác trong hàng đợi chạy tiếp.

Heartbeat nhận thêm `phase=capture|upload`. Chỉ gửi `upload` sau khi runner/native client đã đóng, để nhả khóa tài khoản cho luồng chụp tiếp theo trong lúc tải ảnh nền. Chuyển sang upload không quay lại capture dù heartbeat cũ đến muộn; UUID/lease vẫn thuộc job cũ đến lúc hoàn tất. Worker cũ bỏ qua phase vẫn dùng được; upload ảnh đầu tiên đánh dấu giai đoạn upload. Hết lease, lỗi kết thúc hoặc admin đăng lại đều nhả khóa. Claim lặp cũng kiểm tra lại quyền người đăng và cấu hình danh mục trước khi gửi mật khẩu.

Admin API dưới `/admin/games/accounts/auto`: config, danh sách, tạo, PATCH sửa và POST `{id}/retry`. Mỗi draft có `request_id` UUID; gửi lại request cùng nội dung không tạo job thứ hai. Chỉ chủ sở hữu hoặc admin có quyền xem toàn bộ thấy dữ liệu của acc.

## Kiểm tra cục bộ

Feature tests dùng SQLite `:memory:` trong `phpunit.xml`. Có thể đặt `APP_CONFIG_CACHE` trỏ một file temp không tồn tại để không đọc cache cấu hình triển khai. Chạy `php artisan test --filter=AccountAutoTest` và `NickPublicationTest` để kiểm tra hàng đợi mới cùng luồng đăng thủ công cũ.

`tests/Support/account-auto-fixture.php` và `account-auto-router.php` chỉ dành cho test HTTP trên loopback với SQLite/temp storage riêng. Không dùng trên production và không đưa hai file này vào public document root. Script fixture từ chối DB nằm ngoài temp root, không chạy migration cho DB hiện có của shop.

Fixture bắt buộc đặt `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `ACCOUNT_AUTO_FIXTURE_ROOT` là một thư mục temp mới, `DB_DATABASE=<root>\fixture.sqlite`, `APP_CONFIG_CACHE=<root>\unused-config.php` chưa tồn tại và `APP_URL=http://127.0.0.1:PORT`. Có thể lấy temp path chuẩn Windows bằng `php -r "echo realpath(sys_get_temp_dir());"`; cả đường dẫn ngắn 8.3 cũng được chuẩn hóa để kiểm tra. Cache, session, queue, broadcast và kho ảnh được cô lập trước khi Laravel bootstrap, không cần Redis của shop. Chữ ký dùng literal công khai chỉ dành cho fixture `account-auto-loopback-test-only-key-not-for-production`, tool ID `nro-trading-v3`; fixture không đọc/xuất HMAC key triển khai.

`php tests/Support/account-auto-fixture.php setup` tạo một job giả đã claim sẵn để kiểm tra phục hồi upload. Với test đăng nhập/chụp thật, chỉ truyền thông tin qua biến môi trường: `ACCOUNT_AUTO_LIVE_ACCOUNTS_JSON` là danh sách `{username,password,profile,futureChest?}`, `profile` nhận `mid`, `newborn`, `items`, `event_items`; đặt thêm `ACCOUNT_AUTO_LIVE_HOST`, `ACCOUNT_AUTO_LIVE_PORT`, `ACCOUNT_AUTO_LIVE_SERVERINDEX`. Có thể dùng `ACCOUNT_AUTO_LIVE_USER/PASS/PROFILE/FUTURE_CHEST` cho một acc. Sau đó chạy `php tests/Support/account-auto-fixture.php live-setup`: mọi job để `queued` cho QLTK tự claim, chạy client, chụp, upload và đăng. Mật khẩu game chỉ lưu mã hóa trong SQLite temp, không ghi vào metadata hoặc stdout. Danh sách proxy nhập tại QLTK; fixture không xuất proxy hay tài khoản.

Chạy server `php -S 127.0.0.1:PORT tests/Support/account-auto-router.php` với cùng môi trường, trỏ API của QLTK tới `http://127.0.0.1:PORT/app/v3/`. `/fixture` xem gallery đầy đủ của các Nick vừa đăng; `/fixture.json` trả số lượng, trạng thái, thứ tự ảnh và SHA256 để đối chiếu. `/fixture-media/` chỉ phục vụ PNG thuộc kho public temp; staging vẫn riêng. Đây là trang xem kiểm tra local chỉ đọc, không bỏ qua đăng nhập admin ở ứng dụng thật. `php tests/Support/account-auto-fixture.php verify` đọc cùng báo cáo từ CLI.

Kiểm tra cục bộ ngày 11/12/2026: 42 feature tests / 437 assertions qua, bao gồm luồng đăng thủ công, chặn acc trùng server giữa hai chủ sở hữu, acc khác chạy tiếp, nhả khóa khi upload, heartbeat đến muộn, ràng buộc UNIQUE tại DB và thu hồi quyền trước khi trả lại claim. Test HTTP riêng với acc giả đã xác nhận claim lặp, chuyển phase, từ chối acc chưa tạo nhân vật và trang báo cáo loopback. Các kiểm tra này không thay thế test game thật hoặc xác nhận triển khai production.

# 比特币哈希种子抽奖随机排序

一个纯 PHP 的单页抽奖工具。

输入：

- 参与人数
- 开奖时间
- 时区
- 可选额外种子字符串

输出：

- 参与编号 `1..N` 的随机排序
- 对应的种子区块和种子交易哈希
- 可复现算法说明
- JSON 校验结果

## 启动

```bash
php -S 0.0.0.0:8000
```

然后访问：

```text
http://127.0.0.1:8000
```

## 默认链上数据源

默认会按顺序尝试这些 Esplora 兼容主网接口：

```text
https://blockstream.info/api
https://mempool.space/api
```

如果你有自建 Esplora，或者想切换到其他兼容接口，可以设置环境变量：

```bash
BTC_API_BASE_URL=https://your-esplora.example/api php -S 0.0.0.0:8000
```

如果你希望配置多个候选数据源，程序会按顺序自动回退：

```bash
BTC_API_BASE_URLS=https://your-esplora.example/api,https://blockstream.info/api,https://mempool.space/api php -S 0.0.0.0:8000
```

## 超时配置

程序默认会放宽这两类超时：

- 单次链上 API 请求超时：`45` 秒
- PHP 脚本总执行时间：`120` 秒

如果你的服务器网络较慢，或者前面还有反向代理，可以通过环境变量继续调大：

```bash
BTC_API_TIMEOUT_SECONDS=90 \
BTC_EXECUTION_TIMEOUT_SECONDS=180 \
php -S 0.0.0.0:8000
```

说明：

- `BTC_API_TIMEOUT_SECONDS`：单次访问区块链数据接口的超时秒数
- `BTC_EXECUTION_TIMEOUT_SECONDS`：整次抽奖请求允许执行的总秒数
- `BTC_HTTP_CACHE_TTL_SECONDS`：链上 HTTP 响应短缓存秒数，默认 `30`
- `BTC_IMMUTABLE_HTTP_CACHE_TTL_SECONDS`：区块详情和交易列表等近似不可变响应的缓存秒数，默认 `86400`
- `BTC_CACHE_DIR`：本地缓存目录，默认 `/tmp/btc-lottery-cache`

如果你前面有 Nginx / Caddy / Ingress，`504` 往往还和反代超时有关，可能还需要同步调大反代层的读取超时。

## 可复现规则

1. 把开奖时间按所选时区换算成 UTC Unix 时间戳，精确到秒。
2. 找到满足 `block.timestamp <= 开奖时间` 的最后一个区块。
3. 取该区块交易列表中的最后一个 `txid`，并读取这笔交易的 `txid/version/locktime/size/weight/fee`。
4. 将交易字段、区块字段和 `draw_timestamp_utc` 做稳定编码，计算 `seed_material_hash = sha256(json_encode(...))`。
5. 如果额外种子为空，则 `final_seed = seed_material_hash`；如果不为空，则先计算 `extra_seed_hash = sha256(extra_seed)`，再计算 `final_seed = sha256(seed_material_hash . ":" . extra_seed_hash)`。
6. 对每个参与编号 `i` 计算 `score(i) = sha256(final_seed . ":" . i)`。
7. 按 `score` 升序排列，得到最终编号顺序。

## 文件

- `index.php`：完整应用入口，包含后端逻辑和 WebUI。

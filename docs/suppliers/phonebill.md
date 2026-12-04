# phoneBill 话费对接说明

> 依据文档：phoneBill 商户接入文档（phoneBill 项目的 `docs/api.md`，2026-12-02 版）
> 适用业务线：话费（phoneBill 只卖话费）
> 对接驱动：`phonebill`（`App\Supplier\Phonebill\PhonebillDriver`）。平台在 phoneBill 那边是一个商户，走它的商户开放接口。
> 2026-12-04 接入；phoneBill 自己对接"另一套 phoneBill"时的规则（它的 `docs/project.md` 7.20）可以参考，本驱动的判定与它一致。

## 1. 接口与配置

| 项目 | 说明 |
|---|---|
| 供应商配置 | 平台域名（不含 `/open/v1`）、AppKey、AppSecret（在 phoneBill 商户后台「账户」里看 / 重置）。AppSecret 加密存储，后台打码 |
| IP 白名单 | phoneBill 配了白名单时，要把平台服务器的出口 IP 加到它的商户后台「账户 → IP 白名单」，否则全部返回 `IP_NOT_ALLOWED` |
| 签名 | 公共参数 `app_key`、秒级 `timestamp`、`nonce`；去掉 `sign` 和空值，按参数名升序拼 `k=v&...`（不做 URL 编码），AppSecret 做 HMAC-SHA256 小写十六进制。下单、撤单 POST JSON，查单、余额、商品 GET（参数和签名都在 query string）。`App\Supplier\Phonebill\PhonebillSigner`，测试用上游文档的两组示例核对过 |
| 接口 | 下单 `POST /open/v1/recharge`、查单 `GET /open/v1/order`、撤单 `POST /open/v1/cancel`、查余额 `GET /open/v1/balance`、查商品 `GET /open/v1/products` |
| 没有的 | 商品变更通知、售后接口、安全价（平台不传 `safe_price`，成本保护靠每日商品同步更新成本价） |

## 2. 字段对应

| 平台 | phoneBill |
|---|---|
| `订单号-尝试序号` | `merchant_order_no`（下单、查单、撤单都按它） |
| 供应商商品编码 `HF100:cmcc` | `product_code` 传 `HF100`（去掉运营商后缀） |
| 充值账号 | `mobile` |
| 回调地址 `/notify/{编码}/{令牌}` | 每单随下单传 `notify_url` |
| 供应商订单号 | 上游返回的 `order_no` |
| 实际成本 | 订单信息里的 `amount`（扣款金额） |
| 预存款余额 | `available_balance`（余额 + 授信，上游下单按它判断够不够） |

**供应商商品库按"商品 × 运营商"存**：phoneBill 一个商品可以给几个运营商各定一个价（`prices`），平台的本地商品按运营商分开建，所以同步时每个商品按 `prices` 里的运营商各拆一条，编码 `商品编码:运营商`（运营商 `cmcc` 移动、`cucc` 联通、`ctcc` 电信、`cbn` 广电），名称加运营商后缀（如「话费100（移动）」），成本价就是那个运营商的价格，类型都是直充（`virtual`）。商品列表不分页，只返回为平台开通的在售商品；列表里没出现的不动（跟卡速售一样）。上游没有商品详情接口，建映射时从商品列表里找这一条，下单模板固定只有手机号（`recharge_account`），一单一个。

> 上游商品有多个运营商价格时，号码的运营商和本地商品的运营商对不上（商户选错商品）也能下单成功，上游按号码实际运营商的价格扣款，可能跟映射记的成本价不一样；实际成本以订单返回的 `amount` 为准。

## 3. 结果判定

| 场景 | 平台结果 |
|---|---|
| 下单 `code=OK` | 按 `data.status`：一般是 `processing` 处理中 |
| 下单其它 `code`（`NO_CHANNEL`、`PRODUCT_NOT_AVAILABLE`、`INVALID_SIGN` 等） | 明确失败，换下一家（上游文档 2.3 写明这些都是没建单、没扣款）；`INSUFFICIENT_BALANCE` 另外标出预存款不足（告警财务、刷新余额） |
| HTTP 不是 200、响应解析不了、没有 `code`、超时 | 结果未知，保持处理中，定时查单（上游文档：用同一个订单号查或重试，不能当失败） |
| 查单 / 通知 `status=success` | 成功 |
| 查单 / 通知 `status=failed` | 明确失败（上游已退款，退款金额 = 扣款金额）。成功后又变 `failed`（上游冲正）按"成功后被退款"处理：全额退款自动退给商户并告警 |
| 查单 / 通知 `status=processing` | 处理中。上游人工补发的 `processing` 通知照常应答，不改订单 |
| 查单 `ORDER_NOT_FOUND` | 上游写明是没建成：提交满 2 分钟判失败换下一家，不满 2 分钟按结果未知（防下单请求还在路上）；人工查单不知道提交时间，直接判失败 |
| 查单返回的不是这笔订单 | 结果未知 |

## 4. 结果通知

- POST JSON，所有字段都在签名里：验签、核对 `app_key` 是我们的、`timestamp` 跟服务器相差不超过 300 秒，通过后直接按通知里的状态处理，不再回查。
- 成功应答是字面字符串 `success`（卡速售是 `ok`，由驱动的 `callbackReply()` 给出）；验签不过回 403，上游会在 1、5、15、30、60 分钟后重试。
- 同一订单可能收到多次通知，平台按订单状态幂等。

## 5. 撤单

`POST /open/v1/cancel`（`merchant_order_no`）。`code=OK` 是受理（`cancelling` 撤单中或 `cancelled` 已撤单），结果以通知 / 查单为准：撤成了是 `failed`，没撤住是 `success`；其它 code（`CANCEL_NOT_ALLOWED` 商品没开通撤单等、`CANCEL_REJECTED` 通道或上游拒绝）是拒绝，文案原样给客服看。撤单结果走下单时传的通知地址。

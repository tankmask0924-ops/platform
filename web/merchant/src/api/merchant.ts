import type { ExpressDetail, MovieDetail, Paged, RechargeStats } from '@platform/shared'
import type { QualificationPayload } from '@/qualification'
import { http } from './http'

type Query = Record<string, unknown>

/** 开发设置：App\Controller\Merchant\DevSettingsController */
export interface DevSettings {
  app_key: string | null
  app_secret_generated: boolean
  app_secret_reset_at: string | null
  ip_whitelist: string[]
  /** 重置 AppSecret 要短信验证码时，验证码发到这个手机（打码）；不要验证码时为 null */
  reset_secret_mobile: string | null
}

export interface SecretResult {
  app_key: string
  app_secret: string
  app_secret_reset_at: string
}

export const devSettingsApi = {
  get: () => http.get<DevSettings>('/merchant/dev-settings'),
  generate: () => http.post<SecretResult>('/merchant/dev-settings/app-key'),
  /** 重置 AppSecret：要登录密码，平台启用了短信时还要验证码 */
  resetSecret: (password: string, code: string) => http.post<SecretResult>('/merchant/dev-settings/app-secret/reset', { password, code }),
  sendResetSecretCode: () => http.post<{ mobile: string }>('/merchant/dev-settings/app-secret/reset/code'),
  // body 顶层就是 IP 数组
  updateIpWhitelist: (ips: string[]) => http.put<{ ip_whitelist: string[] }>('/merchant/dev-settings/ip-whitelist', ips),
}

/** 收款账户、付款账号的展示形状：App\Service\Funding\PaymentAccountRules::present() */
export interface PaymentAccount {
  type: 'alipay' | 'bank'
  type_label: string
  account_name: string
  account_no: string
  bank_name: string | null
}

/** 平台分配给自己的收款账户 */
export interface ReceivingAccount extends PaymentAccount {
  id: number
  remark: string | null
}

/** 自己的付款账号，平台审核通过后才能用 */
export interface PayerAccount extends PaymentAccount {
  id: number
  status: 'pending' | 'approved' | 'rejected'
  reject_reason: string | null
  reviewed_at: string | null
  created_at: string | null
  updated_at: string | null
}

export type PaymentAccountForm = { type: 'alipay' | 'bank'; account_name: string; account_no: string; bank_name: string }

export const payerAccountApi = {
  list: () => http.get<PayerAccount[]>('/merchant/payer-accounts'),
  create: (data: PaymentAccountForm) => http.post<PayerAccount>('/merchant/payer-accounts', data),
  update: (id: number, data: PaymentAccountForm) => http.put<PayerAccount>(`/merchant/payer-accounts/${id}`, data),
  remove: (id: number) => http.delete(`/merchant/payer-accounts/${id}`),
  receivingAccounts: () => http.get<ReceivingAccount[]>('/merchant/receiving-accounts'),
}

/** 支付宝转账加款：App\Controller\Merchant\OnlinePaymentController */
export interface OnlinePaymentOptions {
  enabled: boolean
  min_amount: string | null
  max_amount: string | null
  qr_code_url: string | null
  receive_account: string | null
  receive_name: string | null
}

export interface OnlinePayment {
  id: number
  order_no: string
  alipay_order_no: string
  amount: string
  pay_amount: string
  receive_account: string
  receive_name: string
  status: 'pending' | 'paid' | 'cancelled'
  checked_at: string | null
  check_message: string | null
  paid_at: string | null
  created_at: string | null
}

export const onlinePaymentApi = {
  options: () => http.get<OnlinePaymentOptions>('/merchant/online-payments/options'),
  list: (params: Query) => http.get<Paged<OnlinePayment>>('/merchant/online-payments', params),
  create: (data: { alipay_order_no: string; amount: string }) => http.post<OnlinePayment>('/merchant/online-payments', data),
  check: (id: number) => http.post<OnlinePayment>(`/merchant/online-payments/${id}/check`),
  cancel: (id: number) => http.post<OnlinePayment>(`/merchant/online-payments/${id}/cancel`),
}

/** 充值申请：App\Controller\Merchant\RechargeRequestController */
export interface RechargeRequest {
  id: number
  amount: string
  proof_image: string
  transfer_no: string | null
  /** 付款账号、收款账户快照；改版前提交的申请为 null */
  payer: PaymentAccount | null
  receiving: PaymentAccount | null
  paid_at: string | null
  remark: string | null
  status: string
  reject_reason: string | null
  reviewed_at: string | null
  created_at: string | null
}

export const rechargeApi = {
  list: (params: Query) => http.get<Paged<RechargeRequest>>('/merchant/recharge-requests', params),
  submit: (data: {
    amount: string
    proof_image: string
    transfer_no: string
    payer_account_id: number | null
    receiving_account_id: number | null
    paid_at: string
    remark: string
  }) => http.post<RechargeRequest>('/merchant/recharge-requests', data),
}

/** 资金流水：App\Controller\Merchant\BalanceLogController */
export interface BalanceLog {
  id: number
  type: string
  amount: string
  available_before: string
  available_after: string
  frozen_before: string
  frozen_after: string
  order_id: number | null
  /** 关联订单（冻结、扣款、解冻、补扣、退款、返佣等），没有关联订单为 null */
  order_no: string | null
  merchant_order_no: string | null
  business_line: string | null
  rebate_id: number | null
  reason: string | null
  created_at: string | null
}

/** 导出接口：同一套筛选、不分页（后端有 1 万行上限，超了返回 422） */
export type Exported<T> = { data: T[]; total: number }

export const balanceLogApi = {
  list: (params: Query) => http.get<Paged<BalanceLog>>('/merchant/balance-logs', params),
  export: (params: Query) => http.get<Exported<BalanceLog>>('/merchant/balance-logs/export', params),
}

/** 订单：App\Controller\Merchant\OrderController */
export interface Order {
  order_no: string
  merchant_order_no: string
  business_line: string
  status: string
  sale_price: string
  frozen_amount: string
  deducted_amount: string | null
  refunded_amount: string
  created_at: string | null
  completed_at: string | null
  /** 下单到完成的秒数，只有成功订单有 */
  duration_seconds: number | null
  fail_code: number | null
  fail_reason: string | null
  /** 申请撤单：cancelling 撤单中 / rejected 撤单被拒绝 / cancelled 已撤单 */
  cancel_status: 'cancelling' | 'rejected' | 'cancelled' | null
}

export interface NotifyLog {
  attempt_no: number
  url: string
  http_status: number | null
  success: boolean
  response_body: string | null
  created_at: string | null
}

export interface OrderDetail extends Order {
  recharge_account: string | null
  card_no?: string
  card_pwd?: string
  /** 只有快递 / 电影票订单有 */
  express?: ExpressDetail | null
  movie?: MovieDetail | null
  notify_logs: NotifyLog[]
}

export const orderApi = {
  list: (params: Query) => http.get<Paged<Order>>('/merchant/orders', params),
  detail: (orderNo: string) => http.get<OrderDetail>(`/merchant/orders/${encodeURIComponent(orderNo)}`),
  renotify: (orderNo: string) => http.post<{ success: boolean }>(`/merchant/orders/${encodeURIComponent(orderNo)}/renotify`),
  /** 话费申请撤单：供应商支持就去申请，不支持直接拒绝；撤单只是申请，结果以订单状态为准 */
  cancel: (orderNo: string) =>
    http.post<{ order_no: string; status: string; cancel_status: string }>(`/merchant/orders/${encodeURIComponent(orderNo)}/cancel`),
  export: (params: Query) => http.get<Exported<Order>>('/merchant/orders/export', params),
}

/** 售后争议：App\Controller\Merchant\DisputeController */
export interface Dispute {
  id: number
  order_no: string | null
  merchant_order_no: string | null
  business_line: string | null
  sale_price: string | null
  order_status: string | null
  status: string
  result_remark: string | null
  evidence: string[] | null
  submitted_at: string | null
  resolved_at: string | null
}

export const disputeApi = {
  list: (params: Query) => http.get<Paged<Dispute>>('/merchant/disputes', params),
  detail: (id: number) => http.get<Dispute>(`/merchant/disputes/${id}`),
  submit: (orderNo: string) => http.post<Dispute>('/merchant/disputes', { order_no: orderNo }),
}

/** 返佣明细：App\Controller\Merchant\RebateController */
export interface Rebate {
  id: number
  order_no: string | null
  merchant_order_no: string | null
  business_line: string
  sale_price: string | null
  rebate_rate: string
  amount: string
  status: string
  order_completed_at: string | null
  due_at: string | null
  settled_at: string | null
  voided_at: string | null
  clawed_back_at: string | null
  created_at: string | null
}

/** 按当前筛选条件、按状态汇总的笔数和金额 */
export type RebateSummary = Record<string, { count: number; amount: string }>

export const rebateApi = {
  list: (params: Query) => http.get<Paged<Rebate> & { summary: RebateSummary }>('/merchant/rebates', params),
  export: (params: Query) => http.get<Exported<Rebate>>('/merchant/rebates/export', params),
}

/** 资质资料：App\Controller\Merchant\QualificationController */
export interface MerchantQualification {
  id: number
  type: string
  company_name: string | null
  business_license_no: string | null
  business_license_image: string | null
  legal_person_name: string | null
  contact_name: string | null
  contact_phone: string
  id_card_name: string | null
  /** 身份证号只返回后 4 位 */
  id_card_no_masked: string | null
  id_card_images: string[] | null
  status: string
  reject_reason: string | null
  submitted_at: string | null
  reviewed_at: string | null
}

export interface QualificationHistoryItem {
  id: number
  type: string
  status: string
  reject_reason: string | null
  submitted_at: string | null
  reviewed_at: string | null
}

export interface QualificationStatus {
  /** 商户账户状态 */
  status: string
  type: string
  level_name: string | null
  /** 只有被驳回时能重新提交 */
  can_resubmit: boolean
  qualification: MerchantQualification | null
  history: QualificationHistoryItem[]
}

export const qualificationApi = {
  get: () => http.get<QualificationStatus>('/merchant/qualification'),
  resubmit: (data: QualificationPayload) => http.post<QualificationStatus>('/merchant/qualification', data),
  /** 审核中补充 / 更换证件照片：企业传营业执照，个人传身份证正反面 */
  updateImages: (data: { business_license_image?: string | null; id_card_images?: string[] }) =>
    http.put<QualificationStatus>('/merchant/qualification/images', data),
}

/** 上传图片到平台的云存储，返回公开地址：App\Controller\Merchant\UploadController */
export const uploadApi = {
  image: (file: File) => {
    const form = new FormData()
    form.append('file', file)
    return http.post<{ url: string; key: string }>('/merchant/uploads/image', form)
  },
}

/** 首页统计：App\Controller\Merchant\DashboardController，口径见 App\Service\Merchant\DashboardService */
export interface DashboardStats {
  pending_rebate: string
  today: {
    order_count: number
    /** 消费金额 = 实扣 - 已退款 */
    amount: string
    success_count: number
    finished_count: number
    /** 百分比；今天还没有出结果的订单时为 null */
    success_rate: number | null
  }
  /** 近 7 天，最早的在前，最后一项是今天 */
  trend: { date: string; order_count: number; amount: string }[]
}

export const dashboardApi = {
  stats: () => http.get<DashboardStats>('/merchant/dashboard'),
}

/** 服务开通：App\Controller\Merchant\SubscriptionController */
export interface BusinessSubscription {
  business_line: string
  /** false = 平台暂未开放，不能申请 */
  available: boolean
  /** null = 没申请过 */
  status: string | null
  reject_reason: string | null
  /** 平台停用这条业务线的原因（status = suspended 时） */
  suspend_reason: string | null
  suspended_at: string | null
  applied_at: string | null
  reviewed_at: string | null
}

export const subscriptionApi = {
  list: () => http.get<{ data: BusinessSubscription[] }>('/merchant/subscriptions').then((r) => r.data),
  apply: (businessLine: string) =>
    http.post<{ data: BusinessSubscription[] }>('/merchant/subscriptions', { business_line: businessLine }).then((r) => r.data),
}

/** 商品价格：App\Controller\Merchant\ProductController */
export interface PricedProduct {
  id: number
  name: string
  /** 商品图片，没有为 null */
  image_url: string | null
  operator: string | null
  province: string | null
  charge_speed: string | null
  card_type: string | null
  /** 卡券品牌，话费为 null */
  brand_id: number | null
  brand_name: string | null
  /** 卡券是品牌所属的分类，话费是话费分类；没设置时为 null */
  category_id: number | null
  category_name: string | null
  face_value: string
  sale_price: string
  /** 按本商户当前等级算出的每单返佣 */
  rebate: string
}

export interface ProductPriceList {
  business_line: string
  /** false = 平台暂未开放该业务线 */
  available: boolean
  subscribed: boolean
  /** 本等级在该业务线的默认返佣比例（1 = 100%），没设置为 null */
  level_rate: string | null
  data: PricedProduct[]
}

export const productApi = {
  list: (businessLine: string) => http.get<ProductPriceList>('/merchant/products', { business_line: businessLine }),
}

export interface ApiErrorCode {
  code: number
  message: string
  http_status: number
  order_failure: boolean
}

export const apiDocApi = {
  errorCodes: () => http.get<{ data: ApiErrorCode[] }>('/merchant/api-docs/error-codes').then((r) => r.data),
}

/** 自己话费订单的耗时与成功率：App\Controller\Merchant\RechargeStatsController */
export const rechargeStatsApi = {
  get: (params: Query) => http.get<RechargeStats>('/merchant/recharge-stats', params),
}

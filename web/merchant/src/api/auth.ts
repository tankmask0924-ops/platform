import type { LoginForm, LoginResult } from '@platform/shared'
import type { QualificationPayload } from '@/qualification'
import { http } from './http'


/** 对应后端 App\Controller\Merchant\AuthController */
export async function login(form: LoginForm): Promise<LoginResult> {
  return http.post<LoginResult>('/merchant/auth/login', form)
}

/** 两步登录第二步：ticket + 短信验证码换 token */
export const verifyLogin = (ticket: string, code: string) =>
  http.post<{ token: string; username: string }>('/merchant/auth/login/verify', { ticket, code })

export const resendLoginCode = (ticket: string) => http.post<{ mobile: string }>('/merchant/auth/login/resend', { ticket })

export type RegisterForm = QualificationPayload & {
  phone: string
  email: string
  password: string
}

export async function register(form: RegisterForm): Promise<{ id: number; status: string }> {
  return http.post('/merchant/auth/register', form)
}

export interface Me {
  id: number
  type: string
  status: string
  phone: string | null
  email: string | null
  level_id: number | null
  available_balance: string
  frozen_balance: string
  /** 非 null 表示欠款中，下单已暂停 */
  debt_since: string | null
  /** 欠款超过授信额度后再超过预警线 */
  debt_warning: boolean
  /** 授信额度 */
  credit_limit: string
  /** 可用额度 = 可用余额 + 授信额度 */
  spendable_balance: string
  /** 登录要不要短信验证码 */
  sms_login_enabled: boolean
  /** 平台启用了短信 */
  sms_available: boolean
  /** 平台启用了短信、还没绑定手机：先绑定才能用其他功能 */
  must_bind_mobile: boolean
}

export async function fetchMe(): Promise<Me> {
  return http.get<Me>('/merchant/auth/me')
}

export const changePassword = (oldPassword: string, newPassword: string) =>
  http.put<{ token: string }>('/merchant/auth/password', { old_password: oldPassword, new_password: newPassword })

/** 找回密码第一步：给注册手机号发短信验证码；手机号没注册也返回成功 */
export const sendResetCode = (phone: string) =>
  http.post<{ expires_in: number; resend_after: number }>('/merchant/auth/password/reset-code', { phone })

export const resetPassword = (data: { phone: string; code: string; new_password: string }) =>
  http.post<{ success: boolean }>('/merchant/auth/password/reset', data)

/** 绑定 / 修改手机：先给新手机号发验证码 */
export const sendBindCode = (mobile: string) => http.post('/merchant/account/mobile/code', { mobile })

export const bindMobile = (data: { mobile: string; code: string; password: string }) =>
  http.put<{ phone: string }>('/merchant/account/mobile', data)

export const setSmsLogin = (enabled: boolean, password: string) =>
  http.put<{ sms_login_enabled: boolean }>('/merchant/account/sms-login', { enabled, password })

import type { LoginForm, LoginResult } from '@platform/shared'
import { http } from './http'


export async function login(form: LoginForm): Promise<LoginResult> {
  return http.post<LoginResult>('/admin/auth/login', form)
}

/** 两步登录第二步：ticket + 短信验证码换 token */
export const verifyLogin = (ticket: string, code: string) =>
  http.post<{ token: string; username: string }>('/admin/auth/login/verify', { ticket, code })

export const resendLoginCode = (ticket: string) => http.post<{ mobile: string }>('/admin/auth/login/resend', { ticket })

/** 当前登录管理员：App\Service\Admin\AuthService::me() */
export interface Me {
  id: number
  username: string
  real_name: string
  mobile: string | null
  role_id: number
  role_name: string | null
  is_super_admin: boolean
  status: string
  permissions: string[]
}

export const fetchMe = () => http.get<Me>('/admin/auth/me')

export const changePassword = (oldPassword: string, newPassword: string) =>
  http.put<{ token: string }>('/admin/auth/password', { old_password: oldPassword, new_password: newPassword })

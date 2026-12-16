import type { Paged } from '@platform/shared'
import { http } from './http'

type Query = Record<string, unknown>
type Ok = { success: boolean }

/** 管理员账号：App\Controller\Admin\AdminUserController */
export interface AdminUser {
  id: number
  username: string
  real_name: string
  /** 手机号：平台启用短信后，登录验证码发到这里；没有手机号的管理员登不上 */
  mobile: string | null
  role_id: number
  role_name: string | null
  status: string
  last_login_at: string | null
  created_at: string | null
}

export interface RoleOption {
  id: number
  name: string
  is_super_admin: boolean
}

export const adminUserApi = {
  list: (params: Query) => http.get<Paged<AdminUser>>('/admin/admin-users', params),
  roleOptions: () => http.get<RoleOption[]>('/admin/admin-users/role-options'),
  create: (data: { username: string; password: string; real_name: string; mobile: string; role_id: number }) =>
    http.post<AdminUser>('/admin/admin-users', data),
  update: (id: number, data: { real_name?: string; mobile?: string; role_id?: number }) => http.put<AdminUser>(`/admin/admin-users/${id}`, data),
  changeStatus: (id: number, status: string) => http.post<AdminUser>(`/admin/admin-users/${id}/status`, { status }),
  resetPassword: (id: number, password: string) => http.post<Ok>(`/admin/admin-users/${id}/password`, { password }),
}

/** 角色权限：App\Controller\Admin\RoleController */
export interface Role {
  id: number
  name: string
  remark: string | null
  is_system: boolean
  is_super_admin: boolean
  permissions: string[]
  user_count: number
}

export interface Permission {
  code: string
  module: string
  name: string
}

export const roleApi = {
  list: () => http.get<Role[]>('/admin/roles'),
  permissions: () => http.get<Permission[]>('/admin/roles/permissions'),
  create: (data: { name: string; remark: string; permissions: string[] }) => http.post<Role>('/admin/roles', data),
  update: (id: number, data: { name?: string; remark?: string; permissions?: string[] }) => http.put<Role>(`/admin/roles/${id}`, data),
  remove: (id: number) => http.delete<Ok>(`/admin/roles/${id}`),
}

/** 系统参数：App\Controller\Admin\SystemSettingController */
export interface Setting {
  key: string
  name: string
  type: 'int' | 'money'
  unit: string
  min: number | string
  max: number | string
  description: string
  default: number | string
  value: number | string
  is_default: boolean
  updated_by: string | null
  updated_at: string | null
}

export const settingApi = {
  list: () => http.get<Setting[]>('/admin/settings'),
  /** value 为 null 表示恢复默认值 */
  update: (key: string, value: string | number | null) => http.put<Setting[]>(`/admin/settings/${key}`, { value }),
}

/** 系统名称：App\Controller\Admin\SiteSettingController，空字符串表示用默认名称 */
export const siteSettingApi = {
  get: () => http.get<{ site_name: string }>('/admin/site-settings'),
  update: (siteName: string) => http.put<{ site_name: string }>('/admin/site-settings', { site_name: siteName }),
}

/** 系统设置 - 云存储：App\Controller\Admin\StorageSettingController */
export interface StorageSetting {
  configured: boolean
  driver: 'aliyun_oss' | 'tencent_cos' | null
  bucket: string | null
  region: string | null
  access_key_id: string | null
  /** AccessKey Secret 只写不读，这里只告诉有没有设置过 */
  access_key_secret_set: boolean
  domain: string | null
  path_prefix: string
  updated_by: string | null
  updated_at: string | null
}

export interface StorageSettingForm {
  driver: 'aliyun_oss' | 'tencent_cos'
  bucket: string
  region: string
  access_key_id: string
  /** 留空表示不改 */
  access_key_secret: string
  domain: string
  path_prefix: string
}

export const storageSettingApi = {
  get: () => http.get<StorageSetting>('/admin/storage-settings'),
  update: (data: StorageSettingForm) => http.put<StorageSetting>('/admin/storage-settings', data),
  test: () => http.post<{ uploaded: boolean; public_readable: boolean; url: string; message: string }>('/admin/storage-settings/test'),
}

/** 操作日志：App\Controller\Admin\OperationLogController */
export interface OperationLog {
  id: number
  admin_user_id: number
  admin_username: string | null
  admin_real_name: string | null
  module: string
  action: string
  target_type: string | null
  target_id: number | null
  before_data: unknown
  after_data: unknown
  ip: string | null
  created_at: string | null
}

export const operationLogApi = {
  list: (params: Query) => http.get<Paged<OperationLog>>('/admin/operation-logs', params),
}

/** 登录日志：App\Controller\Admin\SecurityLogController */
export interface SecurityLog {
  id: number
  portal: 'admin' | 'merchant'
  event: string
  user_id: number | null
  username: string
  merchant_id: number | null
  merchant_deleted: boolean
  ip: string | null
  user_agent: string | null
  detail: Record<string, unknown> | null
  created_at: string | null
}

export const securityLogApi = {
  list: (params: Query) => http.get<Paged<SecurityLog>>('/admin/security-logs', params),
}

/** 短信配置：App\Controller\Admin\SmsSettingController */
export interface SmsSetting {
  enabled: boolean
  access_key_id: string
  access_key_secret_set: boolean
  sign_name: string
  code_template: string
  /** 启用了并且参数齐全 */
  available: boolean
}

export interface SmsSettingForm {
  enabled: boolean
  access_key_id: string
  /** 留空表示不改 */
  access_key_secret: string
  sign_name: string
  code_template: string
}

export const smsSettingApi = {
  get: () => http.get<SmsSetting>('/admin/sms-settings'),
  update: (data: SmsSettingForm) => http.put<SmsSetting>('/admin/sms-settings', data),
  test: (mobile: string) => http.post<{ success: boolean; message: string }>('/admin/sms-settings/test', { mobile }),
}

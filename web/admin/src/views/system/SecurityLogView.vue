<script setup lang="ts">
import { labelOf, StatusTag, toOptions, usePagedList } from '@platform/shared'
import { onMounted } from 'vue'
import { type SecurityLog, securityLogApi } from '@/api/system'
import { securityEventLabels, securityPortalLabels, securityReasonLabels } from '@/labels'

/** 登录日志：两端的登录成功 / 失败、改密码、找回密码，商户重置密钥、改 IP 白名单、绑定手机、开关登录短信验证 */
const list = usePagedList<SecurityLog, { portal: string; event: string; username: string; ip: string; merchant_id: string; dates: [string, string] | null }>(
  (params) => {
    const { dates, ...rest } = params as Record<string, unknown> & { dates?: [string, string] }
    return securityLogApi.list(dates ? { ...rest, created_from: dates[0], created_to: dates[1] } : rest)
  },
  { portal: '', event: '', username: '', ip: '', merchant_id: '', dates: null },
  20,
)
const { rows, total, page, perPage, loading, filters } = list

function detailText(row: SecurityLog): string {
  const d = row.detail
  if (!d) {
    return '-'
  }
  if (typeof d.reason === 'string') {
    return labelOf(securityReasonLabels, d.reason)
  }
  if (typeof d.enabled === 'boolean') {
    return d.enabled ? '开启' : '关闭'
  }
  if ('before' in d || 'after' in d) {
    const show = (v: unknown) => (Array.isArray(v) ? (v.length ? v.join(', ') : '不限') : (v ?? '无'))
    return `${show(d.before)} → ${show(d.after)}`
  }
  return JSON.stringify(d)
}

onMounted(list.load)
</script>

<template>
  <el-card shadow="never">
    <el-form inline @submit.prevent="list.search">
      <el-form-item>
        <el-select v-model="filters.portal" placeholder="全部后台" clearable style="width: 120px">
          <el-option v-for="o in toOptions(securityPortalLabels)" :key="o.value" v-bind="o" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-select v-model="filters.event" placeholder="全部事件" clearable style="width: 160px">
          <el-option v-for="o in toOptions(securityEventLabels)" :key="o.value" v-bind="o" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-input v-model="filters.username" placeholder="账号（精确）" clearable style="width: 160px" />
      </el-form-item>
      <el-form-item>
        <el-input v-model="filters.ip" placeholder="IP" clearable style="width: 140px" />
      </el-form-item>
      <el-form-item>
        <el-input v-model="filters.merchant_id" placeholder="商户 ID" clearable style="width: 100px" />
      </el-form-item>
      <el-form-item>
        <el-date-picker
          v-model="filters.dates"
          type="daterange"
          value-format="YYYY-MM-DD"
          start-placeholder="开始日期"
          end-placeholder="结束日期"
          style="width: 240px"
        />
      </el-form-item>
      <el-form-item>
        <el-button type="primary" native-type="submit">查询</el-button>
      </el-form-item>
    </el-form>

    <el-table v-loading="loading" :data="rows" border>
      <el-table-column prop="created_at" label="时间" width="170" />
      <el-table-column label="后台" width="90">
        <template #default="{ row }">{{ labelOf(securityPortalLabels, row.portal) }}</template>
      </el-table-column>
      <el-table-column label="账号" min-width="160">
        <template #default="{ row }">
          {{ row.username }}
          <div v-if="row.merchant_id" class="muted">
            <router-link :to="{ name: 'merchant-detail', params: { id: row.merchant_id } }">商户 #{{ row.merchant_id }}</router-link>
            <span v-if="row.merchant_deleted">（已删除）</span>
          </div>
        </template>
      </el-table-column>
      <el-table-column label="事件" width="150">
        <template #default="{ row }"><StatusTag :map="securityEventLabels" :value="row.event" /></template>
      </el-table-column>
      <el-table-column label="说明" min-width="180">
        <template #default="{ row }">{{ detailText(row as SecurityLog) }}</template>
      </el-table-column>
      <el-table-column label="IP" width="140">
        <template #default="{ row }">{{ row.ip ?? '-' }}</template>
      </el-table-column>
      <el-table-column label="User-Agent" min-width="220" show-overflow-tooltip>
        <template #default="{ row }">{{ row.user_agent ?? '-' }}</template>
      </el-table-column>
    </el-table>

    <el-pagination
      v-model:current-page="page"
      v-model:page-size="perPage"
      class="pagination"
      layout="total, sizes, prev, pager, next"
      :total="total"
      @current-change="list.load"
      @size-change="list.search"
    />
  </el-card>
</template>

<style scoped>
.pagination {
  justify-content: flex-end;
  margin-top: 16px;
}

.muted {
  color: #909399;
  font-size: 12px;
}
</style>

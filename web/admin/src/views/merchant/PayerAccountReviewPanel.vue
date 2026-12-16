<script setup lang="ts">
import { payerAccountStatusLabels, StatusTag, usePagedList } from '@platform/shared'
import { ElMessage, ElMessageBox } from 'element-plus'
import { computed, onMounted } from 'vue'
import { type PayerAccount, payerAccountApi } from '@/api/admin'
import { usePermissionStore } from '@/stores/permission'

/** 商户付款账号审核：审核通过后商户才能用它提交充值申请。审核带上看到的版本，商户中途改过要刷新重审。 */
const permission = usePermissionStore()
const canReview = computed(() => permission.can('recharge.manage'))
const list = usePagedList<PayerAccount, { status: string }>(payerAccountApi.list, { status: 'pending' }, 20)
const { rows, total, page, perPage, loading, filters } = list

async function approve(row: PayerAccount) {
  try {
    await ElMessageBox.confirm(`确认商户 #${row.merchant_id} 的付款账号「${row.type_label} ${row.account_name} ${row.account_no}」无误？`, '审核通过', { type: 'warning' })
  } catch {
    return
  }
  await payerAccountApi.approve(row)
  ElMessage.success('已通过')
  await list.load()
}

async function reject(row: PayerAccount) {
  let reason: string
  try {
    const result = await ElMessageBox.prompt('驳回原因（商户可见）', '驳回付款账号', {
      inputValidator: (v) => (v && v.trim() !== '' ? true : '请填写驳回原因'),
    })
    reason = result.value.trim()
  } catch {
    return
  }
  await payerAccountApi.reject(row, reason)
  ElMessage.success('已驳回')
  await list.load()
}

onMounted(async () => {
  await permission.load()
  list.load()
})
</script>

<template>
  <el-radio-group v-model="filters.status" class="toolbar" @change="list.search">
    <el-radio-button value="pending">待审核</el-radio-button>
    <el-radio-button value="approved">已通过</el-radio-button>
    <el-radio-button value="rejected">已驳回</el-radio-button>
    <el-radio-button value="">全部</el-radio-button>
  </el-radio-group>

  <el-table v-loading="loading" :data="rows" border>
    <el-table-column label="商户" width="170">
      <template #default="{ row }">
        <router-link :to="{ name: 'merchant-detail', params: { id: row.merchant_id } }">#{{ row.merchant_id }}</router-link>
        {{ row.merchant_phone ?? row.merchant_email ?? '' }}
      </template>
    </el-table-column>
    <el-table-column prop="type_label" label="类型" width="90" />
    <el-table-column prop="account_name" label="户名 / 实名" min-width="140" />
    <el-table-column prop="account_no" label="账号" min-width="180" />
    <el-table-column label="开户行" min-width="150">
      <template #default="{ row }">{{ row.bank_name ?? '-' }}</template>
    </el-table-column>
    <el-table-column label="状态" width="90">
      <template #default="{ row }"><StatusTag :map="payerAccountStatusLabels" :value="row.status" /></template>
    </el-table-column>
    <el-table-column label="审核" min-width="170">
      <template #default="{ row }">
        <template v-if="row.reviewed_at">{{ row.reviewed_by_name ?? '-' }} · {{ row.reviewed_at }}</template>
        <span v-else>-</span>
        <div v-if="row.reject_reason" class="danger">{{ row.reject_reason }}</div>
      </template>
    </el-table-column>
    <el-table-column prop="updated_at" label="提交时间" width="170" />
    <el-table-column v-if="canReview" label="操作" width="110" fixed="right">
      <template #default="{ row }">
        <template v-if="row.status === 'pending'">
          <el-button link type="primary" @click="approve(row as PayerAccount)">通过</el-button>
          <el-button link type="danger" @click="reject(row as PayerAccount)">驳回</el-button>
        </template>
      </template>
    </el-table-column>
  </el-table>

  <el-pagination
    v-model:current-page="page"
    v-model:page-size="perPage"
    class="pagination"
    layout="total, prev, pager, next"
    :total="total"
    @current-change="list.load"
  />
</template>

<style scoped>
.toolbar {
  margin-bottom: 16px;
}

.pagination {
  justify-content: flex-end;
  margin-top: 16px;
}

.danger {
  color: #f56c6c;
  font-size: 12px;
}
</style>

<script setup lang="ts">
import { StatusTag } from '@platform/shared'
import { Plus } from '@element-plus/icons-vue'
import { ElMessage, ElMessageBox, type FormInstance, type FormRules } from 'element-plus'
import { computed, onMounted, reactive, ref } from 'vue'
import { type RechargeCategory, rechargeCategoryApi } from '@/api/admin'
import { usePermissionStore } from '@/stores/permission'

/**
 * 话费分类（只有一级）：话费商品直接选。运营商、快慢充、省份是商品自己的字段，不用建成分类。
 */
const permission = usePermissionStore()
const canManage = computed(() => permission.can('product.manage'))

const statusLabels = {
  active: { label: '启用', type: 'success' as const },
  disabled: { label: '停用', type: 'info' as const },
}

const categories = ref<RechargeCategory[]>([])
const loading = ref(false)

async function load() {
  loading.value = true
  try {
    categories.value = await rechargeCategoryApi.list()
  } finally {
    loading.value = false
  }
}

const dialog = ref(false)
const editingId = ref<number | null>(null)
const saving = ref(false)
const formRef = ref<FormInstance>()
const form = reactive({ name: '', sort: 0 })
const rules: FormRules = {
  name: [{ required: true, message: '请输入名称', trigger: 'blur' }],
}

function open(row?: RechargeCategory) {
  editingId.value = row?.id ?? null
  Object.assign(form, { name: row?.name ?? '', sort: row?.sort ?? 0 })
  dialog.value = true
}

async function save() {
  const valid = await formRef.value?.validate().catch(() => false)
  if (!valid) {
    return
  }
  saving.value = true
  try {
    const data = { name: form.name.trim(), sort: form.sort }
    editingId.value ? await rechargeCategoryApi.update(editingId.value, data) : await rechargeCategoryApi.create(data)
    ElMessage.success('已保存')
    dialog.value = false
    await load()
  } finally {
    saving.value = false
  }
}

async function toggle(row: RechargeCategory) {
  const next = row.status === 'active' ? 'disabled' : 'active'
  await rechargeCategoryApi.update(row.id, { status: next })
  ElMessage.success(next === 'active' ? '已启用' : '已停用，新建商品时选不到了，已有商品不受影响')
  await load()
}

async function remove(row: RechargeCategory) {
  try {
    await ElMessageBox.confirm(`确定删除分类「${row.name}」吗？`, '删除', { type: 'warning' })
  } catch {
    return
  }
  await rechargeCategoryApi.remove(row.id)
  ElMessage.success('已删除')
  await load()
}

onMounted(load)
</script>

<template>
  <el-card v-loading="loading" shadow="never">
    <template #header>
      <div class="card-header">
        <span>话费分类</span>
        <el-button v-if="canManage" type="primary" :icon="Plus" size="small" @click="open()">新增分类</el-button>
      </div>
    </template>
    <div class="muted block">话费商品直接选分类。运营商、快充/慢充、省份是商品自己的字段，不用另建分类。停用的不能新选，已有商品不受影响；下面还有商品的不能删除。</div>
    <el-table :data="categories" border empty-text="还没有分类，先新增一个">
      <el-table-column prop="name" label="分类" min-width="160" />
      <el-table-column prop="sort" label="排序" width="80" />
      <el-table-column label="商品数" width="90">
        <template #default="{ row }">
          <router-link v-if="row.product_count > 0" :to="{ name: 'products-recharge', query: { category_id: row.id } }">{{ row.product_count }}</router-link>
          <span v-else>0</span>
        </template>
      </el-table-column>
      <el-table-column label="状态" width="80">
        <template #default="{ row }"><StatusTag :map="statusLabels" :value="row.status" /></template>
      </el-table-column>
      <el-table-column v-if="canManage" label="操作" width="160">
        <template #default="{ row }">
          <el-button link type="primary" @click="open(row as RechargeCategory)">编辑</el-button>
          <el-button link :type="row.status === 'active' ? 'warning' : 'success'" @click="toggle(row as RechargeCategory)">
            {{ row.status === 'active' ? '停用' : '启用' }}
          </el-button>
          <el-button link type="danger" :disabled="row.product_count > 0" @click="remove(row as RechargeCategory)">删除</el-button>
        </template>
      </el-table-column>
    </el-table>
  </el-card>

  <el-dialog v-model="dialog" :title="`${editingId ? '编辑' : '新增'}话费分类`" width="420px" @closed="formRef?.clearValidate()">
    <el-form ref="formRef" :model="form" :rules="rules" label-width="70px">
      <el-form-item label="名称" prop="name">
        <el-input v-model="form.name" maxlength="64" placeholder="如 话费快充、话费慢充、流量" />
      </el-form-item>
      <el-form-item label="排序">
        <el-input-number v-model="form.sort" :min="0" :max="9999" step-strictly />
        <div class="muted">数字小的排在前面</div>
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="dialog = false">取消</el-button>
      <el-button type="primary" :loading="saving" @click="save">保存</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.card-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.muted {
  width: 100%;
  color: #909399;
  font-size: 12px;
}

.block {
  margin-bottom: 12px;
}
</style>

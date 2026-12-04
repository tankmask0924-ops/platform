<script setup lang="ts">
import { ImageUpload, money, StatusTag, toOptions } from '@platform/shared'
import { ElMessage, type FormInstance, type FormRules } from 'element-plus'
import { computed, reactive, ref, watch } from 'vue'
import {
  type CardBrand,
  cardBrandApi,
  type Product,
  productApi,
  type ProductForm,
  type RechargeCategory,
  rechargeCategoryApi,
  requiredGoodsType,
  type SupplierGoods,
  uploadApi,
} from '@/api/admin'
import { cardTypeLabels, chargeSpeedLabels, mappingStatusLabels, operatorLabels, productBusinessLineLabels, supplierGoodsTypeLabels } from '@/labels'
import SupplierGoodsPicker from './SupplierGoodsPicker.vue'

const emit = defineEmits<{ saved: [id: number, created: boolean] }>()

const visible = ref(false)
const editingId = ref<number | null>(null)
const saving = ref(false)
const formRef = ref<FormInstance>()

const empty = () => ({
  business_line: 'recharge' as Product['business_line'],
  name: '',
  image_url: null as string | null,
  operator: '',
  province: '',
  charge_speed: '',
  card_type: '',
  brand_id: undefined as number | undefined,
  /** 话费分类（卡券的分类由品牌带出，不在这里选） */
  category_id: undefined as number | undefined,
  face_value: '',
  sale_price: '',
  rebate_amount: '0',
  applicable_region: '',
})
const form = reactive(empty())

// 新建时要选的供应商商品，顺序即优先级（第一个最先尝试）
const goods = ref<SupplierGoods[]>([])
const picker = ref<InstanceType<typeof SupplierGoodsPicker>>()

function openPicker() {
  if (form.business_line === 'card' && !form.card_type) {
    ElMessage.warning('请先选择卡券类型：卡密商品只能配卡密，直充只能配直充')
    return
  }
  const goodsType = requiredGoodsType(form.business_line, form.card_type || null)
  picker.value?.open({
    businessLine: form.business_line,
    goodsType,
    excludeSupplierIds: goods.value.map((g) => g.supplier_id),
    title: `选择供应商商品（${productBusinessLineLabels[form.business_line]?.label ?? form.business_line} · ${supplierGoodsTypeLabels[goodsType].label}）`,
  })
}

function onPick(g: SupplierGoods) {
  goods.value.push(g)
  // 第一个选中的供应商商品带出名称和面值，已经填了的不覆盖
  if (goods.value.length === 1) {
    if (!form.name.trim() && g.name) {
      form.name = g.name
    }
    if (!form.face_value && g.face_value) {
      form.face_value = g.face_value
    }
  }
}

function moveGoods(index: number, delta: number) {
  const target = index + delta
  if (target < 0 || target >= goods.value.length) {
    return
  }
  const list = goods.value
  ;[list[index], list[target]] = [list[target], list[index]]
}

// 换业务线或卡券类型后，已选的供应商商品都对不上了
watch(
  () => [form.business_line, form.card_type],
  () => {
    if (editingId.value === null) {
      goods.value = []
    }
  },
)

const decimal = (label: string) => [
  { required: true, message: `请输入${label}`, trigger: 'blur' },
  { pattern: /^\d+(\.\d{1,2})?$/, message: `${label}必须是非负数，最多两位小数`, trigger: 'blur' },
]
const rules: FormRules = {
  name: [{ required: true, message: '请输入商品名称', trigger: 'blur' }],
  operator: [{ required: true, message: '请选择运营商', trigger: 'change' }],
  card_type: [{ required: true, message: '请选择卡券类型', trigger: 'change' }],
  brand_id: [{ required: true, message: '请选择卡券品牌', trigger: 'change' }],
  category_id: [{ required: true, message: '请选择话费分类', trigger: 'change' }],
  face_value: decimal('面值'),
  sale_price: decimal('售价'),
  rebate_amount: decimal('返佣金额'),
}

// 卡券品牌：只能选启用的；编辑时商品原来的品牌停用了也要能显示
const brands = ref<CardBrand[]>([])
const brandOptions = computed(() =>
  brands.value.filter((b) => b.status === 'active' || b.id === form.brand_id),
)
// 按分类分组显示
const brandGroups = computed(() => {
  const groups = new Map<string, CardBrand[]>()
  for (const b of brandOptions.value) {
    const label = b.category_name ?? '未分类'
    groups.set(label, [...(groups.get(label) ?? []), b])
  }
  return [...groups.entries()].map(([label, items]) => ({ label, items }))
})

// 话费分类：同样只能选启用的，编辑时原来的分类停用了也要能显示
const rechargeCategories = ref<RechargeCategory[]>([])
const rechargeCategoryOptions = computed(() =>
  rechargeCategories.value.filter((c) => c.status === 'active' || c.id === form.category_id),
)

async function loadBrands() {
  ;[brands.value, rechargeCategories.value] = await Promise.all([cardBrandApi.list(), rechargeCategoryApi.list()])
}

/** businessLine：从「话费商品」「卡券商品」哪个列表点的新增，就默认哪条业务线 */
function open(product?: Product, businessLine?: Product['business_line']) {
  editingId.value = product?.id ?? null
  Object.assign(form, empty())
  if (businessLine) {
    form.business_line = businessLine
  }
  goods.value = []
  loadBrands()
  if (product) {
    Object.assign(form, {
      business_line: product.business_line,
      name: product.name,
      image_url: product.image_url,
      operator: product.operator ?? '',
      province: product.province ?? '',
      charge_speed: product.charge_speed ?? '',
      card_type: product.card_type ?? '',
      brand_id: product.brand_id ?? undefined,
      category_id: product.business_line === 'recharge' ? (product.category_id ?? undefined) : undefined,
      face_value: product.face_value,
      sale_price: product.sale_price,
      rebate_amount: product.rebate_amount,
      applicable_region: product.applicable_region ?? '',
    })
  }
  visible.value = true
}

defineExpose({ open })

async function save() {
  const valid = await formRef.value?.validate().catch(() => false)
  if (!valid) {
    return
  }
  if (editingId.value === null && goods.value.length === 0) {
    ElMessage.warning('请至少选择一个供应商商品')
    return
  }
  const data: ProductForm = {
    name: form.name.trim(),
    image_url: form.image_url,
    province: form.province.trim() || null,
    face_value: form.face_value,
    sale_price: form.sale_price,
    rebate_amount: form.rebate_amount,
    applicable_region: form.applicable_region.trim() || null,
  }
  // 后端对不属于该业务线的字段直接报错，只发对应业务线的字段
  if (form.business_line === 'recharge') {
    data.operator = form.operator
    data.charge_speed = form.charge_speed || null
    data.category_id = form.category_id ?? null
  } else {
    data.card_type = form.card_type
    data.brand_id = form.brand_id ?? null
  }
  saving.value = true
  try {
    let id: number
    if (editingId.value === null) {
      data.business_line = form.business_line
      data.supplier_goods_ids = goods.value.map((g) => g.id)
      id = (await productApi.create(data)).id
      ElMessage.success('已创建，新商品默认下架，确认售价和返佣后再上架')
    } else {
      id = (await productApi.update(editingId.value, data)).id
      ElMessage.success('已保存')
    }
    visible.value = false
    emit('saved', id, editingId.value === null)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <el-dialog v-model="visible" :title="editingId === null ? '新增商品' : '编辑商品'" :width="editingId === null ? '760px' : '560px'" @closed="formRef?.clearValidate()">
    <el-form ref="formRef" :model="form" :rules="rules" label-width="100px">
      <el-form-item label="业务线">
        <el-radio-group v-model="form.business_line" :disabled="editingId !== null">
          <el-radio-button v-for="o in toOptions(productBusinessLineLabels)" :key="o.value" :value="o.value">{{ o.label }}</el-radio-button>
        </el-radio-group>
      </el-form-item>
      <el-form-item v-if="form.business_line === 'card'" label="卡券类型" prop="card_type">
        <el-select v-model="form.card_type" placeholder="请选择" :disabled="editingId !== null">
          <el-option v-for="o in toOptions(cardTypeLabels)" :key="o.value" :value="o.value" :label="o.label" />
        </el-select>
        <div v-if="editingId !== null" class="tip">已关联供应商商品，卡密 / 直充不能再改</div>
      </el-form-item>
      <el-form-item v-if="form.business_line === 'card'" label="分类 / 品牌" prop="brand_id">
        <el-select v-model="form.brand_id" placeholder="选择品牌（按分类分组）" filterable style="width: 260px">
          <el-option-group v-for="g in brandGroups" :key="g.label" :label="g.label">
            <el-option v-for="b in g.items" :key="b.id" :value="b.id" :label="b.status === 'active' ? b.name : `${b.name}（已停用）`" />
          </el-option-group>
        </el-select>
        <router-link :to="{ name: 'card-brands' }" target="_blank" class="gap-left tip-link">管理分类和品牌</router-link>
      </el-form-item>
      <el-form-item v-if="editingId === null" label="供应商商品" required>
        <div class="goods">
          <el-table v-if="goods.length" :data="goods" border size="small">
            <el-table-column label="优先级" width="70">
              <template #default="{ $index }">{{ $index }}</template>
            </el-table-column>
            <el-table-column label="供应商" min-width="110">
              <template #default="{ row }">{{ row.supplier_name ?? `#${row.supplier_id}` }}</template>
            </el-table-column>
            <el-table-column label="商品" min-width="160">
              <template #default="{ row }">{{ row.name ?? '-' }}<span class="muted">（{{ row.code }}）</span></template>
            </el-table-column>
            <el-table-column label="类型" width="65">
              <template #default="{ row }">
                <StatusTag v-if="row.goods_type" :map="supplierGoodsTypeLabels" :value="row.goods_type" />
                <span v-else class="muted">未知</span>
              </template>
            </el-table-column>
            <el-table-column label="成本价" width="85" align="right">
              <template #default="{ row }">{{ money(row.cost_price) }}</template>
            </el-table-column>
            <el-table-column label="状态" width="65">
              <template #default="{ row }"><StatusTag :map="mappingStatusLabels" :value="row.status" /></template>
            </el-table-column>
            <el-table-column label="操作" width="120">
              <template #default="{ $index }">
                <el-button link :disabled="$index === 0" @click="moveGoods($index, -1)">上移</el-button>
                <el-button link :disabled="$index === goods.length - 1" @click="moveGoods($index, 1)">下移</el-button>
                <el-button link type="danger" @click="goods.splice($index, 1)">移除</el-button>
              </template>
            </el-table-column>
          </el-table>
          <el-button class="add-goods" @click="openPicker">{{ goods.length ? '再加一个供应商' : '选择供应商商品' }}</el-button>
          <div class="tip">每个供应商选一个，按上面的顺序尝试；编码、成本价、状态、库存从供应商商品带过来，之后自动同步</div>
        </div>
      </el-form-item>
      <el-form-item label="名称" prop="name">
        <el-input v-model="form.name" maxlength="128" />
      </el-form-item>
      <el-form-item label="商品图片">
        <ImageUpload v-model="form.image_url" :upload="uploadApi.image" />
      </el-form-item>
      <template v-if="form.business_line === 'recharge'">
        <el-form-item label="话费分类" prop="category_id">
          <el-select v-model="form.category_id" placeholder="请选择" filterable style="width: 260px">
            <el-option v-for="c in rechargeCategoryOptions" :key="c.id" :value="c.id" :label="c.status === 'active' ? c.name : `${c.name}（已停用）`" />
          </el-select>
          <router-link :to="{ name: 'recharge-categories' }" target="_blank" class="gap-left tip-link">管理话费分类</router-link>
        </el-form-item>
        <el-form-item label="运营商" prop="operator">
          <el-select v-model="form.operator" placeholder="请选择">
            <el-option v-for="o in toOptions(operatorLabels)" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="充值速度">
          <el-select v-model="form.charge_speed" clearable placeholder="不限">
            <el-option v-for="o in toOptions(chargeSpeedLabels)" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="省份">
          <el-input v-model="form.province" maxlength="32" placeholder="留空表示全国" />
        </el-form-item>
      </template>
      <el-form-item label="面值" prop="face_value">
        <el-input v-model="form.face_value"><template #prepend>¥</template></el-input>
      </el-form-item>
      <el-form-item label="售价" prop="sale_price">
        <el-input v-model="form.sale_price"><template #prepend>¥</template></el-input>
      </el-form-item>
      <el-form-item label="返佣金额" prop="rebate_amount">
        <el-input v-model="form.rebate_amount"><template #prepend>¥</template></el-input>
        <div class="tip">商户实际返佣 = 返佣金额 × 商户等级比例</div>
      </el-form-item>
      <el-form-item label="适用地区">
        <el-input v-model="form.applicable_region" maxlength="64" placeholder="选填" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="visible = false">取消</el-button>
      <el-button type="primary" :loading="saving" @click="save">保存</el-button>
    </template>
  </el-dialog>
  <SupplierGoodsPicker ref="picker" @select="onPick" />
</template>

<style scoped>
.gap-left {
  margin-left: 8px;
}

.tip-link {
  font-size: 12px;
}

.tip {
  color: #909399;
  font-size: 12px;
}

.goods {
  width: 100%;
}

.add-goods {
  margin-top: 8px;
}

.muted {
  color: #909399;
}
</style>

<script setup lang="ts">
import { ImageUpload } from '@platform/shared'
import { uploadApi } from '@/api/merchant'
import type { QualificationForm } from '@/qualification'

/**
 * 资质资料的表单项，放在父组件的 el-form 里用（规则见 qualificationRules）。
 * uploadable：能不能传证件照片。上传要登录，注册页传 false，注册后在「资质资料」页补。
 */
const form = defineModel<QualificationForm>({ required: true })
const props = defineProps<{ uploadable?: boolean }>()
</script>

<template>
  <template v-if="form.type === 'company'">
    <el-form-item label="公司名称" prop="company_name">
      <el-input v-model="form.company_name" maxlength="128" />
    </el-form-item>
    <el-form-item label="营业执照号" prop="business_license_no">
      <el-input v-model="form.business_license_no" maxlength="64" />
    </el-form-item>
    <el-form-item label="法人姓名" prop="legal_person_name">
      <el-input v-model="form.legal_person_name" maxlength="64" />
    </el-form-item>
    <el-form-item label="联系人" prop="contact_name">
      <el-input v-model="form.contact_name" maxlength="64" />
    </el-form-item>
    <el-form-item v-if="props.uploadable" label="营业执照">
      <ImageUpload v-model="form.business_license_image" :upload="uploadApi.image" />
    </el-form-item>
  </template>
  <template v-else>
    <el-form-item label="姓名" prop="id_card_name">
      <el-input v-model="form.id_card_name" maxlength="64" />
    </el-form-item>
    <el-form-item label="身份证号" prop="id_card_no">
      <el-input v-model="form.id_card_no" maxlength="18" />
    </el-form-item>
    <el-form-item v-if="props.uploadable" label="身份证照片">
      <div class="id-cards">
        <ImageUpload v-model="form.id_card_front" :upload="uploadApi.image" placeholder="人像面" />
        <ImageUpload v-model="form.id_card_back" :upload="uploadApi.image" placeholder="国徽面" />
      </div>
    </el-form-item>
  </template>
  <el-form-item label="联系电话" prop="contact_phone">
    <el-input v-model="form.contact_phone" maxlength="20" />
  </el-form-item>
  <el-form-item v-if="!props.uploadable">
    <div class="tip">{{ form.type === 'company' ? '营业执照' : '身份证' }}照片可以在注册后登录，到「资质资料」页上传。</div>
  </el-form-item>
</template>

<style scoped>
.id-cards {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.tip {
  color: #909399;
  font-size: 12px;
  line-height: 1.6;
}
</style>

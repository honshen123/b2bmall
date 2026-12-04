<template>
  <view class="detail-page b2b-fade-in">
    <PageState :loading="loading" :error="errorMsg" :empty="!loading && !product" @retry="loadDetail">
      <template v-if="product">
        <!-- 全宽 1:1 大图商品展示区（得物 / Shopify B2B 风格） -->
        <view class="gallery-wrap">
          <swiper class="gallery" indicator-dots circular @change="onSwiperChange">
            <swiper-item v-for="(img, i) in galleryImages" :key="i">
              <image :src="img" mode="aspectFill" class="gallery-img" />
            </swiper-item>
          </swiper>
          <text class="img-counter b2b-num">{{ currentImgIdx + 1 }} / {{ galleryImages.length }}</text>
        </view>

        <!-- 价格与商品核心信息主区 -->
        <view class="price-hero">
          <view class="price-top">
            <PriceDisplay
              :final-price="selectedSku?.final_price || product.final_price"
              :retail-price="selectedSku?.retail_price || product.retail_price"
              :price-source="selectedSku?.price_source || product.price_source"
              :unit="selectedSku?.unit || product.unit"
            />
            <view class="stock-pill" :class="(selectedSku?.available_qty ?? product.total_available_qty) > 0 ? 'ok' : 'oos'">
              可配 {{ selectedSku?.available_qty ?? product.total_available_qty }}
            </view>
          </view>

          <text class="prod-title">{{ product.name }}</text>
          <text v-if="product.subtitle" class="prod-sub">{{ product.subtitle }}</text>

          <!-- 得物式结构化 B2B 采购参数网格 -->
          <view class="spec-grid">
            <view class="spec-cell">
              <text class="sc-k">商品编码</text>
              <text class="sc-v b2b-num">{{ selectedSku?.sku_code || product.spu_code || '-' }}</text>
            </view>
            <view class="spec-cell">
              <text class="sc-k">起订量 MOQ</text>
              <text class="sc-v b2b-num">{{ selectedSku?.min_order_qty || product.min_order_qty }}{{ product.unit || '件' }}</text>
            </view>
            <view class="spec-cell">
              <text class="sc-k">包装规则</text>
              <text class="sc-v">
                {{ (selectedSku?.is_whole_case_only ?? product.is_whole_case_only) ? `仅整箱 (${selectedSku?.case_pack_qty || product.case_pack_qty}/箱)` : `支持散件 (${selectedSku?.case_pack_qty || product.case_pack_qty}/箱)` }}
              </text>
            </view>
            <view class="spec-cell">
              <text class="sc-k">价格机制</text>
              <text class="sc-v primary">
                {{ storeStore.isApproved ? ((selectedSku?.price_source || product.price_source) === 'AGREEMENT' ? '门店专属协议价' : '总部统一批发价') : '参考零售价(未审核)' }}
              </text>
            </view>
          </view>
        </view>

        <!-- 多规格批量选购区 -->
        <view class="sku-section">
          <view class="sec-head">
            <text class="sec-title">选择订货规格</text>
            <text class="sec-tip">支持多规格一次性批量加购</text>
          </view>

          <view
            v-for="sku in product.skus || []"
            :key="sku.id"
            class="sku-row"
            :class="{ selected: selectedSku?.id === sku.id || (batchQty[sku.id] || 0) > 0 }"
            @click="selectedSku = sku"
          >
            <view class="sku-info">
              <text class="sku-name">{{ sku.sku_name }}</text>
              <text class="sku-spec">{{ sku.spec_text }} · 编码 {{ sku.sku_code }}</text>
              <view class="sku-price-line b2b-num">
                <text class="sku-price">¥{{ storeStore.isApproved ? sku.final_price : sku.retail_price }}</text>
                <text class="sku-stock" :class="sku.available_qty > 0 ? 'ok' : 'oos'">库存 {{ sku.available_qty }}</text>
              </view>
            </view>

            <view @click.stop>
              <DsQtyStepper
                :model-value="batchQty[sku.id] || 0"
                :min-order-qty="sku.min_order_qty || 1"
                :case-pack-qty="sku.case_pack_qty || 1"
                :whole-case-only="Boolean(sku.is_whole_case_only)"
                :max="sku.available_qty"
                :disabled="sku.available_qty <= 0"
                @update:model-value="(v) => (batchQty[sku.id] = v)"
                @below-min="() => (batchQty[sku.id] = 0)"
              />
            </view>
          </view>
        </view>

        <!-- 商品详情说明区 -->
        <view v-if="product.description" class="desc-section">
          <text class="sec-title">商品详情</text>
          <text class="desc-text">{{ product.description }}</text>
        </view>

        <!-- 现代商城底部固定采购栏 -->
        <view class="b2b-dock mall-dock">
          <view class="dock-bag" @click="goCart">
            <text class="dock-bag-label">购物清单</text>
            <text v-if="cartStore.totalQty > 0" class="dock-badge b2b-num">{{ cartStore.totalQty }}</text>
          </view>
          <view class="dock-summary b2b-num">
            <text class="sum-qty">已选 {{ selectedSkuCount }} 规格 · {{ totalSelectedQty }} 件</text>
            <text class="sum-amt">¥{{ totalSelectedAmount }}</text>
          </view>
          <button
            class="dock-cta"
            :loading="submitting"
            :disabled="!storeStore.isApproved || totalSelectedQty <= 0"
            @click="submitBatchAdd"
          >
            {{ storeStore.isApproved ? '加入购物清单' : '审核通过后可下单' }}
          </button>
        </view>
      </template>
    </PageState>
  </view>
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { catalogApi } from '@/api/catalog'
import { cartApi } from '@/api/cart'
import { useCartStore } from '@/stores/cart'
import { useStoreInfoStore } from '@/stores/store'
import type { ProductItem, ProductSku } from '@/types/models'
import PageState from '@/components/PageState.vue'
import PriceDisplay from '@/components/PriceDisplay.vue'
import DsQtyStepper from '@/components/DsQtyStepper.vue'

const cartStore = useCartStore()
const storeStore = useStoreInfoStore()
const productId = ref(0)
const product = ref<ProductItem | null>(null)
const selectedSku = ref<ProductSku | null>(null)
const currentImgIdx = ref(0)
const batchQty = reactive<Record<number, number>>({})
const loading = ref(false)
const submitting = ref(false)
const errorMsg = ref('')

const galleryImages = computed(() => {
  if (!product.value) return []
  return product.value.images?.length ? product.value.images : [product.value.cover_image]
})

const selectedSkuCount = computed(() => Object.values(batchQty).filter((n) => n > 0).length)
const totalSelectedQty = computed(() => Object.values(batchQty).reduce((s, n) => s + n, 0))
const totalSelectedAmount = computed(() => {
  const skus = product.value?.skus || []
  const sum = skus.reduce((acc, s) => acc + (batchQty[s.id] || 0) * Number(storeStore.isApproved ? s.final_price : s.retail_price), 0)
  return sum.toFixed(2)
})

function onSwiperChange(e: { detail?: { current?: number } }) {
  currentImgIdx.value = Number(e?.detail?.current || 0)
}

function goCart() {
  uni.switchTab({ url: '/pages/cart/index' })
}

async function loadDetail() {
  loading.value = true
  errorMsg.value = ''
  try {
    product.value = await catalogApi.getProductDetail(productId.value)
    if (product.value.skus?.length) {
      selectedSku.value = product.value.skus[0]
    }
  } catch (e: unknown) {
    errorMsg.value = (e as Error).message
  } finally {
    loading.value = false
  }
}

async function submitBatchAdd() {
  if (!storeStore.isApproved) return uni.showToast({ title: '门店审核通过后可批量加购', icon: 'none' })
  const items = Object.entries(batchQty)
    .filter(([, q]) => q > 0)
    .map(([skuId, qty]) => ({ sku_id: Number(skuId), qty }))
  if (!items.length) {
    uni.showToast({ title: '请先选择至少一个规格数量', icon: 'none' })
    return
  }
  submitting.value = true
  try {
    await cartApi.batchAdd(items)
    await cartStore.fetchCart().catch(() => {})
    uni.showToast({ title: '已加入门店购物清单', icon: 'success' })
    setTimeout(() => uni.switchTab({ url: '/pages/cart/index' }), 500)
  } finally {
    submitting.value = false
  }
}

onLoad((opts) => {
  productId.value = Number(opts?.id || 0)
  if (productId.value > 0) loadDetail()
})
</script>

<style scoped lang="scss">
.detail-page {
  min-height: 100vh;
  background: var(--ds-bg-page);
  padding-bottom: calc(168rpx + constant(safe-area-inset-bottom));
  padding-bottom: calc(168rpx + env(safe-area-inset-bottom));
}
.gallery-wrap { position: relative; width: 100%; aspect-ratio: 1 / 1;
  max-height: 750rpx; background: #FFFFFF; }
.gallery { width: 100%; height: 100%; }
.gallery-img { width: 100%; height: 100%; display: block; }
.img-counter {
  position: absolute;
  right: 24rpx;
  bottom: 24rpx;
  font-size: 21rpx;
  font-weight: 600;
  color: #FFFFFF;
  background: rgba(20, 27, 41, 0.58);
  padding: 6rpx 18rpx;
  border-radius: 999rpx;
}

.price-hero {
  background: #FFFFFF;
  padding: 28rpx 28rpx 26rpx;
  margin-bottom: 16rpx;
}
.price-top { display: flex; justify-content: space-between; align-items: flex-start; }
.stock-pill { font-size: 21rpx; font-weight: 600; padding: 6rpx 16rpx; border-radius: 999rpx; }
.stock-pill.ok { background: var(--ds-success-bg); color: var(--ds-success); }
.stock-pill.oos { background: var(--ds-error-bg); color: var(--ds-error); }
.prod-title {
  display: block;
  font-size: 34rpx;
  font-weight: 700;
  line-height: 1.4;
  color: var(--ds-text-primary);
  margin-top: 18rpx;
}
.prod-sub { display: block; font-size: 24rpx; color: var(--ds-text-secondary); margin-top: 8rpx; }

/* 得物式四宫格结构化采购参数 */
.spec-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14rpx;
  margin-top: 22rpx;
  padding: 18rpx;
  background: var(--ds-bg-subtle);
  border-radius: 14rpx;
}
.spec-cell { display: flex; flex-direction: column; gap: 4rpx; }
.sc-k { font-size: 20rpx; color: var(--ds-text-muted); }
.sc-v { font-size: 23rpx; font-weight: 600; color: var(--ds-text-primary); }
.sc-v.primary { color: var(--ds-primary); }

.sku-section, .desc-section {
  background: #FFFFFF;
  padding: 24rpx 28rpx 18rpx;
  margin-bottom: 16rpx;
}
.sec-head { display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 18rpx; }
.sec-title { display: block; font-size: 29rpx; font-weight: 700; color: var(--ds-text-primary); }
.sec-tip { font-size: 22rpx; color: var(--ds-text-muted); }

.sku-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16rpx;
  padding: 20rpx;
  border: 1.5rpx solid var(--ds-border);
  border-radius: 16rpx;
  margin-bottom: 14rpx;
  background: #FFFFFF;
}
.sku-row.selected { border-color: var(--ds-primary); background: var(--ds-primary-soft); }
.sku-info { flex: 1; min-width: 0; }
.sku-name { display: block; font-size: 27rpx; font-weight: 700; color: var(--ds-text-primary); }
.sku-spec { display: block; font-size: 21rpx; color: var(--ds-text-secondary); margin-top: 4rpx; }
.sku-price-line { display: flex; align-items: center; gap: 14rpx; margin-top: 8rpx; }
.sku-price { font-size: 28rpx; font-weight: 800; color: var(--ds-primary); }
.sku-stock { font-size: 21rpx; font-weight: 600; }
.sku-stock.ok { color: var(--ds-success); }
.sku-stock.oos { color: var(--ds-error); }
.desc-text { display: block; font-size: 25rpx; color: var(--ds-text-secondary); line-height: 1.7; margin-top: 12rpx; }

.mall-dock { display: flex; align-items: center; gap: 18rpx; }
.dock-bag {
  position: relative;
  padding: 12rpx 18rpx;
  border-radius: 14rpx;
  background: var(--ds-surface-muted);
}
.dock-bag-label { font-size: 22rpx; font-weight: 600; color: var(--ds-text-primary); }
.dock-badge {
  position: absolute;
  top: -10rpx;
  right: -10rpx;
  min-width: 32rpx;
  height: 32rpx;
  line-height: 32rpx;
  text-align: center;
  padding: 0 8rpx;
  border-radius: 999rpx;
  background: var(--ds-error);
  color: #FFFFFF;
  font-size: 19rpx;
  font-weight: 700;
}
.dock-summary { flex: 1; text-align: right; }
.sum-qty { display: block; font-size: 21rpx; color: var(--ds-text-secondary); }
.sum-amt { display: block; font-size: 34rpx; font-weight: 800; color: var(--ds-primary); line-height: 1.15; }
.dock-cta {
  width: 260rpx;
  height: 82rpx;
  line-height: 82rpx;
  border-radius: 999rpx;
  background: var(--ds-primary);
  color: #FFFFFF;
  font-size: 27rpx;
  font-weight: 700;
  margin: 0;
  border: none;
}
.dock-cta[disabled] { opacity: 0.45; }
</style>

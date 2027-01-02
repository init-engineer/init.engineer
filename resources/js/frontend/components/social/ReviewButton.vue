<template>
  <div class="d-flex justify-content-center" aria-live="polite">
    <div v-if="error || pending === 'check'" class="text-center">
      <p v-if="error" class="mb-1">{{ error }}</p>
      <button type="button" class="btn btn-secondary btn-sm" :disabled="pending !== null" @click="request('check')">
        {{ pending ? '確認中…' : '重新確認' }}
      </button>
    </div>
    <div v-else class="w-100 text-center">
      <div v-if="choice === null" class="text-nowrap">
        <button
          v-for="(label, action) in { yes: '通過', no: '否決' }"
          :key="action"
          type="button"
          class="btn mb-2 mx-0"
          :class="action"
          :disabled="pending !== null"
          @click="request(action)"
        >
          <span v-if="pending === action" class="spinner-border spinner-border-sm" role="status">
            <span class="sr-only">投票中</span>
          </span>
          <template v-else>{{ label }}</template>
        </button>
      </div>
      <p v-else class="mb-1">
        {{ choice ? '您投了同意票' : '您投了反對票' }}
      </p>

      <template v-if="count">
        <div v-if="total" class="progress">
          <div
            v-for="side in ['yes', 'no']"
            :key="side"
            class="progress-bar progress-bar-striped progress-bar-animated"
            role="progressbar"
            :aria-label="side === 'yes' ? '通過' : '否決'"
            :aria-valuenow="count[side]"
            :aria-valuemin="0"
            :aria-valuemax="total"
            :style="{ width: percentage(side), backgroundColor: side === 'yes' ? '#1abc9c' : '#d8495a' }"
          ></div>
        </div>
        <div class="d-flex justify-content-between">
          <span>通過 {{ count.yes }}<br v-if="total">{{ percentage('yes') }}</span>
          <span>否決 {{ count.no }}<br v-if="total">{{ percentage('no') }}</span>
        </div>
      </template>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { useReview } from './review.js';

const props = defineProps({
  cid: { type: Number, required: true },
  point: Number,
  yes: Number,
  no: Number,
});
const { choice, count, pending, error, request } = useReview(props);
const total = computed(() => count.value ? count.value.yes + count.value.no : 0);
const percentage = side => total.value ? (count.value[side] / total.value * 100).toFixed(2) + '%' : '';
</script>

<style scoped>
.btn.yes, .btn.no {
  display: inline-block;
  margin: 0px;
  padding: 2px;
  width: 60px;
  height: 48px;
  border-radius: 4px;
  color: #ffffff;
  position: relative;
  cursor: pointer;
}
.btn.yes {
  background-color: rgb(26, 188, 156);
  margin-right: 6px;
}
.btn.yes:hover {
  background-color: rgb(29, 200, 166);
}
.btn.no {
  background-color: rgb(216, 73, 90);
}
.btn.no:hover {
  background-color: rgb(231, 79, 97);
}
</style>

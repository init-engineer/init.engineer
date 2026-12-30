<template>
  <div style="position: relative; height: 400px">
    <Line v-if="data" :data="data" :options="options" aria-label="大頭菜價格預測範圍" />
  </div>
</template>

<script setup>
import 'chart.js/auto';
import { computed } from 'vue';
import { Line } from 'vue-chartjs';

const props = defineProps({ chartdata: Object });
const options = { responsive: true, maintainAspectRatio: false };
const colors = ['255, 186, 73', '32, 163, 158', '239, 91, 91'];

function gradient({ chart, datasetIndex }) {
  const fill = chart.ctx.createLinearGradient(0, 0, 0, chart.height);
  const alpha = datasetIndex === 0 ? [1, 0.8, 0.6] : [0.4, 0.2, 0];
  alpha.forEach((a, i) => fill.addColorStop(i / 2, 'rgba(' + colors[datasetIndex] + ', ' + a + ')'));
  return fill;
}

const data = computed(() => props.chartdata && ({
  ...props.chartdata,
  datasets: props.chartdata.datasets.map(dataset => ({ ...dataset, fill: true, backgroundColor: gradient })),
}));
</script>

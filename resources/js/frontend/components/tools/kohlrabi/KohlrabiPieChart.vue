<template>
  <div style="position: relative; height: 400px">
    <Pie :data="data" :options="options" :plugins="[emptyMessage]" aria-label="預測型態機率" />
  </div>
</template>

<script setup>
import 'chart.js/auto';
import { computed } from 'vue';
import { Pie } from 'vue-chartjs';

const props = defineProps({ chartdata: Array });
const data = computed(() => ({
  labels: ['波型', '三期型', '遞減型', '四期型'],
  datasets: [{
    backgroundColor: ['#ff5f54', '#ffe74c', '#33f78b', '#3891a6'],
    data: props.chartdata ?? [],
  }],
}));
const options = { responsive: true, maintainAspectRatio: false };
const emptyMessage = {
  id: 'emptyMessage',
  afterDraw({ ctx, width, height, data }) {
    const values = data.datasets[0].data;
    if (!values.length || values.some(value => Number(value) !== 0)) return;
    ctx.save();
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.font = Math.min(36, width / 11) + 'px Helvetica';
    ctx.fillStyle = getComputedStyle(ctx.canvas).color;
    ctx.fillText('慘了 ... 預測失效', width / 2, height / 2);
    ctx.restore();
  },
};
</script>

<template>
  <div>
    <img :class="imageClass" :style="imageStyle" :src="src" :width="width" :height="height"
         alt="放大檢視投稿圖片" role="button" tabindex="0" @click="$refs.preview.showModal()"
         @keydown.enter="$refs.preview.showModal()" @keydown.space.prevent="$refs.preview.showModal()" />
    <dialog ref="preview" aria-label="投稿圖片" @click="$refs.preview.close()">
      <button type="button" class="close" aria-label="關閉">&times;</button>
      <img :src="src" alt="投稿圖片" />
    </dialog>
  </div>
</template>

<script setup>
defineProps({
  src: { type: String, required: true },
  width: { type: Number, default: 100 },
  height: { type: Number, default: 100 },
  imageClass: { type: String, default: 'img-fluid rounded' },
  imageStyle: { type: String, default: '' },
});
</script>

<style scoped>
img { object-fit: cover; cursor: pointer; }
dialog { border: 0; padding: 0; background: transparent; }
dialog img { max-width: 90vw; max-height: 90vh; }
dialog::backdrop { background: rgba(0, 0, 0, .8); }
dialog button { position: absolute; right: 0; padding: .5rem; background: white; }
</style>

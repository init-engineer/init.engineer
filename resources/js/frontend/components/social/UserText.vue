<template>
  <p><template v-for="(part, index) in parts" :key="index"><a v-if="index % 2 && safe(part)" :href="part" rel="noopener noreferrer ugc nofollow" target="_blank">{{ part }}</a><template v-else>{{ part }}</template></template></p>
</template>

<script>
export default {
  props: { text: { type: String, required: true } },
  computed: {
    parts() {
      return this.text.split(/(https?:\/\/[^\s<>"'\\，。！？、（）]+)/iu);
    },
  },
  methods: {
    safe(value) {
      try {
        const url = new URL(value);
        return ["https:", "http:"].includes(url.protocol) && !url.username && !url.password;
      } catch {
        return false;
      }
    },
  },
};
</script>

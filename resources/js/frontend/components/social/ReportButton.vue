<template>
  <div class="my-2">
    <button v-if="!expanded && !message" type="button" class="btn btn-sm report-toggle"
      @click="expanded = true">檢舉{{ label }}</button>
    <form v-if="expanded" class="d-flex flex-wrap align-items-center" @submit.prevent="submit">
      <select v-model="reason" :aria-label="label + '檢舉原因'" required class="form-control form-control-sm w-auto mr-2 my-1">
        <option disabled value="">檢舉原因</option>
        <option value="ad">廣告</option>
        <option value="fraud">詐騙</option>
        <option value="gambling">博弈</option>
        <option value="flood">洗版</option>
        <option value="other">其他</option>
      </select>
      <button class="btn btn-sm btn-info mr-2 my-1" :disabled="busy || !reason">送出檢舉</button>
      <button type="button" class="btn btn-sm report-toggle my-1" :disabled="busy" @click="expanded = false">取消</button>
    </form>
    <small v-if="message" role="status">{{ message }}</small>
  </div>
</template>

<script>
export default {
  props: {
    cid: { type: Number, required: true },
    comment: Number,
    label: { type: String, default: "文章" },
  },
  data() {
    return { reason: "", expanded: false, busy: false, message: "" };
  },
  methods: {
    async submit() {
      if (this.busy || !this.reason) return;
      this.busy = true;
      const suffix = this.comment ? "/comments/" + this.comment : "";
      try {
        const { data } = await axios.post("/api/social/cards/" + this.cid + suffix + "/report", { reason: this.reason });
        if (data.reported !== true) throw new Error("report");
        this.expanded = false;
        this.message = data.duplicate ? "您已檢舉過這則內容。" : "已送交管理員複核。";
      } catch {
        this.message = "檢舉未送出，請確認登入狀態後重試。";
      } finally {
        this.busy = false;
      }
    },
  },
};
</script>

<style scoped>
.report-toggle {
  color: inherit;
  border-color: currentColor;
}
.report-toggle:hover, .report-toggle:focus {
  text-decoration: underline;
}
</style>

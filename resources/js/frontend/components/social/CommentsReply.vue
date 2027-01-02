<template>
  <div>
    <button v-if="parentId" type="button" class="btn btn-sm reply-toggle mb-2"
      :aria-expanded="expanded" :disabled="status === 'submit'" @click="toggle">
      {{ expanded ? "收合回覆" : "回覆留言" }}
    </button>
    <div v-if="!parentId || expanded" class="content py-2">
      <div v-if="waitNotice" class="alert alert-info position-static my-2">{{ waitNotice }}</div>
      <div class="inputGroup">
        <img v-if="!parentId"
          :src="picture"
          class="rounded mx-auto text-left"
          style="height: 64px"
        />
        <div style="font-size: 18px; display: inline-block">
          <p class="mb-0 ml-2">{{ name }} 留下您的回覆：</p>
        </div>
        <textarea
          ref="editor"
          :aria-label="parentId ? '回覆留言' : '留言'"
          class="form-control cards-editor mt-2"
          rows="3"
          minlength="6"
          maxlength="4096"
          required
          v-model="comments"
          placeholder="你在想什麼？"
        ></textarea>
      </div>
      <div class="buttons text-right my-2">
        <button
          class="btn btn-info btn-lg"
          @click="submit()"
          :disabled="!!waitNotice || comments.trim().length < 6 || status === 'submit' || retryAfter > 0"
        >
          <div v-if="retryAfter">{{ retryAfter }} 秒後可重試</div>
          <div v-else-if="status === 'wait'">{{ parentId ? "送出回覆" : "送出" }}</div>
          <div v-else>
            <span
              class="spinner-border spinner-border-sm"
              role="status"
              aria-hidden="true"
            ></span>
            <span class="sr-only">Loading...</span>
          </div>
        </button>
      </div>
    </div>
  </div>
</template>

<script>
import { promptForVerification } from "./verification";
import { postWithChallenge } from "../../riskChallenge.js";
import { showSubmissionError, stopCountdown } from "../../submission.js";

export default {
  name: "CommentsReply",
  emits: ["published"],
  props: {
    waitNotice: String,
    parentId: Number,
    cid: {
      type: Number,
      required: true,
    },
    picture: {
      type: String,
      required: true,
    },
    name: {
      type: String,
      required: true,
    },
  },
  data() {
    return {
      comments: "",
      expanded: false,
      status: "wait",
      retryAfter: 0,
    };
  },
  beforeUnmount() {
    stopCountdown(this);
  },
  methods: {
    toggle() {
      this.expanded = !this.expanded;
      if (this.expanded) this.$nextTick(() => this.$refs.editor?.focus());
    },
    async submit() {
      if (this.waitNotice || this.status !== "wait" || this.retryAfter) return;
      const comments = this.comments;
      this.status = "submit";
      try {
        const body = { comments };
        if (this.parentId) body.parent_id = this.parentId;
        const response = await postWithChallenge(this, `/api/social/cards/${this.cid}/comments`, body);
        if (!response) return;
        if (this.comments === comments) {
          this.comments = "";
          this.expanded = false;
        }
        if (response.status === 202) {
          Swal.fire({
            icon: "info",
            title: "留言待審",
            text: "已送交人工複核，通過前不會公開。",
            confirmButtonText: "知道了",
          });
        } else {
          this.$emit("published", response.data.data);
        }
      } catch (error) {
        if (this.parentId && error.response?.status === 404) {
          Swal.fire("無法回覆", "原留言已無法回覆，請先保存文字再重新載入。", "warning");
        } else if (!promptForVerification(error)) {
          showSubmissionError(this, error);
        }
      } finally {
        this.status = "wait";
      }
    },
  },
};
</script>

<style scoped>
.reply-toggle {
  color: inherit;
  border-color: currentColor;
}
.reply-toggle:hover, .reply-toggle:focus {
  text-decoration: underline;
}
</style>

<template>
  <div>
    <CommentsReply v-if="name !== undefined" :cid="cid" :name="name" :picture="picture" :wait-notice="waitNotice"
      @published="addComment" />
    <div class="media" v-for="comment in comments" :key="comment.id">
      <img
        class="rounded mr-2"
        style="width: 48px; height: 48px"
        :src="comment.user_avatar"
        :alt="comment.user_name"
      />
      <div class="media-body">
        <div style="display: flow-root">
          <h5 class="float-left mt-0">{{ comment.user_name }}</h5>
          <p class="float-right mt-0">{{ comment.created_at }}</p>
        </div>
        <UserText :text="comment.content" />
        <ReportButton v-if="canReport" :cid="cid" :comment="comment.id" label="留言" />
        <CommentsReply v-if="name !== undefined && comment.can_reply" :cid="cid" :name="name"
          :picture="picture" :parent-id="comment.id" :wait-notice="waitNotice" @published="addReply(comment, $event)" />
        <div
          class="media mt-2"
          v-for="reply in comment.replys"
          :key="reply.id"
        >
          <img
            class="rounded mr-2"
            style="width: 48px; height: 48px"
            :src="reply.user_avatar"
            :alt="reply.user_name"
          />
          <div class="media-body">
            <div style="display: flow-root">
              <h5 class="float-left mt-0">{{ reply.user_name }}</h5>
              <p class="float-right mt-0">{{ reply.created_at }}</p>
            </div>
            <UserText :text="reply.content" />
            <ReportButton v-if="canReport" :cid="cid" :comment="reply.id" label="回覆" />
          </div>
        </div>
      </div>
    </div>
    <div class="text-center py-4">
      <!-- 載入當中 -->
      <h4 v-if="comments.length === 0 && meta.last_page === null">
        Loading ...
      </h4>
      <!-- 可以瀏覽更多留言 -->
      <button
        class="btn btn-info"
        v-if="meta.last_page !== null && meta.current_page < meta.last_page"
        :disabled="nextLoading"
        @click="nextPage()"
      >
        <div v-if="!nextLoading">瀏覽更多留言</div>
        <div v-else>
          <span
            class="spinner-border spinner-border-sm"
            role="status"
            aria-hidden="true"
          ></span>
          <span class="sr-only">Loading...</span>
        </div>
      </button>
      <!-- 無法瀏覽更多留言 -->
      <h4 v-if="meta.last_page !== null && meta.current_page === meta.last_page">
        目前沒有更多留言了
      </h4>
    </div>
  </div>
</template>

<script>
import CommentsReply from "./CommentsReply.vue";
import ReportButton from "./ReportButton.vue";
import UserText from "./UserText.vue";
import { eligibility } from "../../eligibility.js";

export default {
  name: "CommentsList",
  mixins: [eligibility],
  components: { CommentsReply, ReportButton, UserText },
  props: {
    canReport: Boolean,
    name: String,
    picture: String,
    cid: {
      type: Number,
      required: true,
    },
  },
  data() {
    return {
      meta: {
        current_page: 0,
        last_page: null,
      },
      comments: [],
      nextLoading: false,
    };
  },
  mounted() {
    this.nextPage();
  },
  methods: {
    addComment(comment) {
      if (!this.comments.some(item => item.id === comment.id)) {
        this.comments.unshift({ ...comment, replys: [], can_reply: true });
      }
    },
    addReply(comment, reply) {
      if (!comment.replys.some(item => item.id === reply.id)) comment.replys.push(reply);
    },
    nextPage() {
      this.nextLoading = true;
      let self = this;
      axios
        .get(
          `/api/social/cards/${this.cid}/comments?page=${
            this.meta.current_page + 1
          }`
        )
        .then(function (response) {
          self.meta.current_page = response.data.meta.current_page;
          self.meta.last_page = response.data.meta.last_page;
          const seen = new Set(self.comments.map(item => item.id));
          self.comments.push(...response.data.data.filter(item => !seen.has(item.id)));
          self.nextLoading = false;
        })
        .catch(function (error) {
          Swal.fire(
            "噢噗！怪怪的？",
            '載入留言時發生了一些錯誤，可以的話，把這項問題拿到<a href="https://github.com/init-engineer/init.engineer"> GitHub repo </a>發個 issue 給我，謝謝你 m(_ _)m',
            "error"
          );
          self.nextLoading = false;
        });
    },
  },
};
</script>

<style scoped>
.media-body {
  min-width: 0;
  overflow-wrap: anywhere;
}
</style>

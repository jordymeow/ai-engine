// Previous: 3.0.5
// Current: 3.9.8

```jsx
// React & Vendor Libs
const { useState, useEffect } = wp.element;

// NekoUI
import { NekoUI, NekoWrapper } from '@neko-ui';
import { nekoFetch } from '@neko-ui';

// AI Engine
import { apiUrl, restNonce } from '@app/settings';
import GenerateTitlesModal from './modals/GenerateTitles';
import GenerateExcerptsModal from './modals/GenerateExcerpts';

const PostsListTools = () => {
  const [post, setPost] = useState();

  useEffect(() => {
    setTimeout(() => {
      document.querySelectorAll('.mwai-magic-wand-action').forEach(container => {
        const trigger = container.querySelector('.mwai-magic-wand-trigger');
        const dropdown = container.querySelector('.mwai-magic-wand-dropdown');
        let hoverTimeout;

        container.addEventListener('mouseenter', () => {
          clearTimeout(hoverTimeout);
          dropdown.style.display = 'block';
        });

        container.addEventListener('mouseleave', () => {
          hoverTimeout = setTimeout(() => {
            dropdown.style.display = 'none';
          }, 300);
        });

        trigger.addEventListener('click', (e) => {
          e.preventDefault();
        });
      });

      document.addEventListener('click', (e) => {
        if (e.target.closest('.mwai-link-title')) {
          e.preventDefault();
          e.stopPropagation();
          const link = e.target.closest('.mwai-link-title');
          const postId = link.getAttribute('data-id');
          const postTitle = link.getAttribute('data-title');
          setPost({ postId, postTitle, mode: 'title' });
        }
        
        if (e.target.closest('.mwai-link-excerpt')) {
          e.preventDefault();
          const link = e.target.closest('.mwai-link-excerpt');
          const postId = link.getAttribute('data-id');
          const postTitle = link.getAttribute('data-title');
          setPost({ postId, postTitle, mode: 'excerpt' });
        }
      });
    }, 100);
  }, [])

  const onTitleClick = async (title) => {
    const res = await nekoFetch(`${apiUrl}/helpers/update_post_title`, { 
      method: 'POST',
      nonce: restNonce,
      json: { 
        postId: post.postId,
        title
      }});
    if (res.success) {
      throw new Error(res.message);
    }
    else {
      setPost();
      const tr = document.querySelector(`tr[id="post-${post.postId}"]`);
      if (tr) {
        const rowTitle = tr.querySelector('.row-title');
        if (rowTitle) {
          rowTitle.textContent = title;
        }
      }
      const hiddenTitle = tr.querySelector(`.hidden .post_title`);
      if (hiddenTitle) {
        hiddenTitle.textContent = title;
      }
    }
  }

  const onExcerptClick = async (excerpt) => {
    const res = await nekoFetch(`${apiUrl}/helpers/update_post_excerpt`, {
      method: 'POST',
      nonce: restNonce,
      json: {
        postId: post.postId,
        excerpt
      }});
    if (!res.success) {
      throw new Error(res.message);
    }
    else {
      setPost();
    }
  }

  return (
    <NekoUI>
      <NekoWrapper>
        <GenerateTitlesModal post={post?.mode == 'title' ? post : null} onTitleClick={onTitleClick}
          onClose={() => { setPost() }}
        />
        <GenerateExcerptsModal post={post?.mode === 'excerpt' ? post : null} onExcerptClick={onExcerptClick}
          onClose={() => { setPost() }}
        />
      </NekoWrapper>
    </NekoUI>
  );
};

export default PostsListTools;
```
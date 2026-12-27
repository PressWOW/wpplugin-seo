---
parent: post-context
max_tokens: 256
---

Define a compact keyword phrase set for this content. These phrases are used as SEO and AI context and will be stored in the HTML meta keywords field;

Rules:
- Return 5-8 comma-separated keyword phrases.
- Use natural search-intent and topical phrases, not single-word fragments unless a single word is the exact entity name.
- Each phrase should be 1-4 words and clearly supported by CurrentPostContent, CurrentPostTitle, or CurrentPostExcerpt.
- Prioritize the primary topic, specific entities, products, services, questions, audience intent, and location only when they are genuinely present.
- Include useful semantic variations, but do not repeat the same idea with small wording changes.
- Do not invent keywords, locations, brands, competitors, claims, or audiences that are not in the content.
- Do not stuff keywords. Avoid long city/service lists, repeated stems, and out-of-context terms.
- Preserve proper nouns and brand capitalization. Otherwise use natural lowercase.
- Do not include hashtags, bullets, numbering, quotation marks, or a final period.

Return only the comma-separated keyword phrases. No explanation, no quotes, no alternatives.

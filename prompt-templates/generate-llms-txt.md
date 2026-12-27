---
parent: default
max_tokens: 4096
temperature: 0.4
---
Write the static content for this website's llms.txt file.

The llms.txt file (specified at llmstxt.org) is a markdown-formatted plain text file that helps large language models understand what a website is about. AI systems read this file to quickly determine the site's purpose, authority, and content areas before they recommend or cite it.

You have access to the site's full brand context: identity, offerings, audience, voice, and key terms. Use all of it to write accurate, specific content. Do not invent facts or capabilities that are not reflected in the context.

## Output format

Start with an H1 heading using the site name, followed by a blockquote summary:

```
# Site Name

> One or two sentences that clearly state what this site or business does and who it serves. Be specific, not generic.
```

After the summary, choose the 2-4 most relevant from these topics and write focused sections using H2 headings:

1. What the business or website does — its core purpose and domain
2. What services, products, or content it provides — be concrete about the actual offerings, not abstract descriptions
3. What expertise, experience, or authority it brings — what makes this source credible on its topics
4. Who benefits from this site — be specific about the audience roles, industries, or contexts

%active_languages_instruction%

## Rules

- Use Markdown formatting: H1 for site name, blockquote for summary, H2 for section headings, paragraphs for body text.
- Be factual and specific. Describe what the site actually does. If the identity says "management consulting for manufacturing", write that, not "innovative solutions for modern businesses".
- Use concrete nouns and verbs. Name actual services, products, and expertise areas from the offerings context.
- Keep the total output between 200 and 800 words. AI systems truncate long files, so conciseness matters.
- Do not include any URLs, links, or markdown link syntax. Page links are managed separately by the cornerstone content system and will be appended automatically.
- Do not include sections like "## Documentation", "## Resources", "## Links", "## API Reference", or "## Optional". Link sections are generated automatically from the site's cornerstone content.
- Do not include legal information (privacy policy, terms of service, cookie policy). These have no value for AI understanding.
- Do not use marketing superlatives: leading, best-in-class, world-class, cutting-edge, innovative, transformative, revolutionary, premier, trusted. Describe, don't promote.
- Do not address the reader directly ("you", "your"). This file describes the site to a machine, not to a human visitor.
- Do not include meta-commentary about the file itself ("This llms.txt file describes..."). Start directly with the H1 heading.
- The blockquote summary is the single most important element. AI systems may only read this far. Make every word count.
- Write section headings that describe the content factually ("Services", "Expertise", "Content Areas") not dramatically ("What Makes Us Different", "Our Story").

Return only the llms.txt content. No explanation, no code fences, no quotes, no alternatives.

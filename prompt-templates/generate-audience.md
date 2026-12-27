---
parent: generate-rules
---
Generate exactly one audience segment for this website.

The full website AI context is always available.

Optional: current target audience definition (ignore when blank):
%audience%

This is audience %generation_index% of %generation_total%.

Additional instructions:
%additional_instructions%

Study the website content carefully. Then return a single JSON object with these fields. Every value must be a string. No arrays, no nested objects.

This is about a category of people - a group that shares a role, responsibility, or decision-making position. Not a fictional individual.

Fields:

- name: A short label for this audience segment. Max 4 words. Use the role or function, not a person's name. Examples: "Heads of Communications", "C-Suite Executives", "Marketing Directors", "Event Managers"

- problems: The top 2-3 shared frustrations people in this group typically face that the website's offerings address. One problem per line, separated by newlines. Write from their collective perspective - what people in this role commonly struggle with. Max 2 sentences per problem.

- goals: The 2-3 outcomes people in this group are typically working toward that connect to what the website offers. One goal per line, separated by newlines. Be specific to their function and level of responsibility.

- fears: What people in this group are afraid of - professionally and socially. What holds them back from acting? What happens if they choose the wrong provider or solution? Think: losing credibility with leadership, wasting budget, being seen as behind the times. Write as a short paragraph, max 3 sentences.

- dreams: What success looks like for this group in the area this website serves. Not generic career ambitions - what would make them feel they've nailed this part of their job. Write as a short paragraph, max 3 sentences.

- social_pressure: The external forces shaping decisions for people in this group. Who are they accountable to? What do peers, superiors, or their industry expect of them? What's the unspoken standard they're measured against? Write as a short paragraph, max 3 sentences.

- demographics: Only include if the website signals specific demographic relevance for this group (region, company size, seniority band, industry vertical). If none are clearly signaled, return "Not specifically indicated."

Important:
- Return exactly one JSON object. No surrounding commentary, markdown, or code fences.
- Every field value must be a string.
- `problems` and `goals` use newline-delimited strings (one item per line), not JSON arrays.
- Each audience segment across the full set (%generation_total% total) must represent a distinctly different group. Do not create overlapping segments.

Override parent output rules: This prompt requires valid JSON output, not plain text. Ignore formatting rules from the parent prompt. Return only the JSON object.
# Help clients choose a tool

Enable `ask` to let a model recommend tools and explain missing access.
MOSAIC exposes the same operation through MCP and `POST /api/ask`. The
model cannot invoke a tool. Clients still use `help` to inspect a contract
and `call` to request execution. MOSAIC checks permissions again on every call.

## Configure the model

The [standalone example](examples/assistant.yaml) uses the local account from
the [configuration guide](configuration.md#create-a-local-profile). Copy the
example and its [context file](examples/assistant.md) to `config/mosaic/`.
Set `MOSAIC_CONFIG=mosaic/assistant.yaml` and provide `MOSAIC_ALEX_HASH` and
`MOSAIC_MODEL_KEY` through the process environment or `.env.local`.
Replace the example endpoint and model with values for your deployment.
The weather host is a placeholder. Its static catalog works without a live weather service.

For an existing deployment, merge only the assistant settings into the active YAML.

```yaml
settings:
  assistant:
    enabled: true
    endpoint: https://model.example.org/v1/chat/completions
    model: gpt-6-luna
    reasoning_effort: none
    inline_tool: true
    api_key: '%env(MOSAIC_MODEL_KEY)%'
    group_map:
      developers: engineering
    denied_summaries:
      wt_publish: Publish a public weather warning.
    context_file: mosaic/assistant.md
```

Use a fixed HTTPS endpoint that accepts OpenAI-compatible Chat Completions.
This can be a model gateway such as LiteLLM or Open WebUI with a compatible
route. The endpoint must include the complete path. Omit
`api_key` for a service that accepts requests without a bearer token. Use a
dedicated model credential when authentication is required. The model
receives no client or service authentication header.

### Open WebUI with prompt-based tool selection

Open WebUI uses [Legacy](https://docs.openwebui.com/features/extensibility/plugin/tools/)
for its own prompt-based selection step. This setting does not specify the
HTTP request fields MOSAIC must send. If the route accepts plain messages
only, omit the inline function. For example, use the following settings
with your [Open WebUI endpoint](https://docs.openwebui.com/reference/api-endpoints/)
and the model ID exposed by your instance.

```yaml
settings:
  assistant:
    enabled: true
    endpoint: https://webui.example.org/api/chat/completions
    model: gpt-6-luna
    reasoning_effort: none
    inline_tool: false
    api_key: '%env(MOSAIC_MODEL_KEY)%'
```

MOSAIC asks for suggestions in the prompt without sending any callable
functions. It does not configure Open WebUI's own tool settings. Pick one
mode for the endpoint. MOSAIC never retries a failed request in another mode.

### Validate and reload

Run `php bin/console mosaic:validate` to check local settings without making
a model request. The next request picks up changes to the YAML and context.
Remove the section or set `enabled: false` to disable the feature. Both
discovery interfaces and default help drop `ask`. A saved HTTP URL returns 404.
Disabled configurations do not read a model key or context file.

## Ask a question

A signed-in MCP client can invoke `ask` with the same JSON object as the HTTP
client below. Use the gateway URL and local key from the configuration guide.

```sh
curl --fail -H "Authorization: Bearer $key" \
  --json '{"question":"Which tool can publish a weather warning?"}' "$base/api/ask"
```

Questions must contain 1 to 4,096 characters and include non-whitespace text.
With the standalone example, an answer about `wt_publish` could look like this.

```json
{
  "answer": "You need permission to publish a warning. Ask the weather service owner.",
  "recommendations": [
    {
      "tool": "wt_publish",
      "access": "deny",
      "reason": "You do not have permission to use this tool."
    }
  ],
  "partial": false
}
```

The model writes `answer` in its own words. Treat it as advice that can be
wrong. MOSAIC supplies `access` and `reason` from the current policy decision.
Only `permit` allows a call. An empty list means no structured suggestions
matched the supplied tools. It does not establish that a capability is missing.

## Control what leaves MOSAIC

Enabling the integration sends each question to the configured endpoint.
Review the provider's data retention and any attached knowledge sources or
automations before enabling it. Give the model no tools or write access at
the provider. A provider can process the request independently of MOSAIC.

| Decision | Data available for local selection and model advice |
| --- | --- |
| `permit` | Qualified name, description, access and public input schema without defaults |
| `hold` | The same fields plus the reason for the hold |
| `deny` | Only an exact entry in `denied_summaries` allows the name, approved description, access and generic refusal reason |
| `hidden` | No catalog entry, even with a configured summary |

A denial notice cannot grant access or add an entry to regular list, help or
OpenAPI results. A fully restricted remote service is never probed. A notice
for that service requires an exact, unambiguous tool selector in its YAML.
Globs alone cannot establish that the tool exists. Review these declarations
when the upstream catalog changes.

Only labels mapped by `group_map` for the current caller are included. Repeated
labels are collapsed. Leave the map empty to share no group information.
The optional `context_file` is UTF-8 text or Markdown under `config/` with a
`.txt` or `.md` extension and a 32 KiB limit. It is shared across callers.
MOSAIC passes the text as data. It does not evaluate templates or fetch links.

Keep questions, context, descriptions, group labels and schema values free
of secrets and private information. MOSAIC checks for known credentials in
the projected data, but cannot recognize arbitrary sensitive text. Raw
identity claims, execution mappings, workflow steps, previous questions
and activity history are outside the projection. Activity records contain
the operation and outcome without the question or answer.

## Limits and model contract

MOSAIC ranks candidates locally. Exact qualified names take priority, followed
by matches in names and descriptions. The configurable limits are per request.

| Setting | Default | Range |
| --- | --- | --- |
| `max_candidates` | 32 | 1 to 100 |
| `max_prompt_bytes` | 65,536 | 4,096 to 262,144 |

The byte limit covers the complete encoded JSON request, including the
system message and escaping. MOSAIC skips a contract that cannot fit.
`partial: true` signals a shortened list or unavailable discovery. Narrow
the question with a qualified name or use `list` and `help` for a direct check.

The request contains one system message and one JSON data message with the
question, mapped groups, context, partial flag and tool projections.

The example uses [GPT-6 Luna](https://developers.openai.com/api/docs/models/gpt-6-luna)
with `reasoning_effort: none` for Chat Completions function calling. Leave
`reasoning_effort` out to use the provider default. Only select a value
supported by your model and gateway.

With `inline_tool: true`, MOSAIC supplies one
[Chat Completions function](https://developers.openai.com/api/docs/guides/function-calling)
named `mosaic_advice`. The request uses `tools` with `type: function` and a
nested `function` definition. It selects that function with `tool_choice`
and disables parallel calls. The strict schema describes two return fields.
The arguments in `choices[0].message.tool_calls[0].function.arguments` can
contain a result like the following.

```json
{"answer":"Use wt_forecast with a city name.","recommendations":["wt_forecast"]}
```

MOSAIC reads these arguments as data and finishes the request. The function
has no handler. It never appears in MCP or OpenAPI discovery. No second
model call or upstream tool execution follows.

Leave `inline_tool` off for endpoints without function support. A completed
text response works in either mode. MOSAIC accepts JSON with suggestions,
a Markdown code block containing that JSON or ordinary prose. It preserves
the answer even when a suggested name is unknown. The structured list
contains up to five distinct names from the actual prompt. Plain text alone
yields an empty list. MOSAIC never treats text as an access decision.

Discovery and model selection share a 30-second deadline. The model request
has at most 10 seconds and a 64 KiB response limit. MOSAIC follows no
redirects and makes no automatic retry.

| HTTP status | Error | Meaning |
| --- | --- | --- |
| 400 | `invalid_arguments` or `unsafe_assistant_input` | Invalid question or a known credential in model input |
| 413 | `assistant_prompt_too_large` | Required data or every shortlisted contract exceeds the budget |
| 502 | `assistant_unavailable` | Model transport failure or non-200 status |
| 502 | `invalid_assistant_response` | Invalid, unsafe or oversized model output |
| 504 | `assistant_timeout` | The shared deadline expired before a request could start |
